<?php
require 'config.php';
require_login();
$userId = current_user_id();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

const NOTE_TITLE_MAX   = 150;
const NOTE_CONTENT_MAX = 10000;   // max visible characters (text only, tags not counted)
const NOTE_HTML_MAX    = 60000;   // max stored HTML size (the TEXT column holds 65,535 bytes)

// ---------- Summernote helpers ----------
// Tags a note may contain. Everything else is removed (its text is kept).
function note_allowed_tags() {
    return ['p','br','b','strong','i','em','u','s','strike','ul','ol','li',
            'h1','h2','h3','h4','blockquote','pre','code','a'];
}

// Clean HTML from the editor so it is safe to store and show (prevents XSS).
function clean_note_html($html) {
    $html = (string) $html;
    if (trim($html) === '') return '';
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $dom->getElementsByTagName('div')->item(0);
    if (!$root) return '';
    clean_note_node($root);
    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $dom->saveHTML($child);
    }
    return trim($out);
}

function clean_note_node(DOMNode $node) {
    $allowed = note_allowed_tags();
    $dropWhole = ['script','style','iframe','object','embed','noscript','template','svg','math','form','input','textarea','button','img'];
    foreach (iterator_to_array($node->childNodes) as $child) {
        if ($child->nodeType === XML_TEXT_NODE) continue;
        if ($child->nodeType !== XML_ELEMENT_NODE) { $node->removeChild($child); continue; }
        $tag = strtolower($child->nodeName);
        if (in_array($tag, $dropWhole, true)) { $node->removeChild($child); continue; }
        clean_note_node($child);
        if (!in_array($tag, $allowed, true)) {          // unwrap: keep the children, drop the tag
            while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
            $node->removeChild($child);
            continue;
        }
        $href = ($tag === 'a') ? trim($child->getAttribute('href')) : '';
        foreach (iterator_to_array($child->attributes) as $attr) {   // strip every attribute...
            $child->removeAttribute($attr->name);
        }
        if ($tag === 'a' && preg_match('#^(https?://|mailto:)#i', $href)) {   // ...except safe link targets
            $child->setAttribute('href', $href);
            $child->setAttribute('target', '_blank');
            $child->setAttribute('rel', 'noopener noreferrer');
        }
    }
}

// Visible text of a note (used for the length limit and the "is it empty?" check).
function note_plain_text($html) {
    $t = str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>', '</h1>', '</h2>', '</h3>', '</h4>'], "\n", (string) $html);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
    return trim(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $t));
}

// Old notes were saved as plain text; new ones are HTML from Summernote.
function note_is_rich($c) {
    return (bool) preg_match('/^\s*<(p|h[1-4]|ul|ol|blockquote|pre|div)\b/i', (string) $c);
}

// HTML ready to show on the page.
function note_render($c) {
    return note_is_rich($c) ? clean_note_html($c) : nl2br(e($c));
}

$errors  = [];
$editing = null;   // note being edited, if any
$form    = ['title' => '', 'content' => ''];

// ---------- Handle POST (add / update / delete) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
        die('Invalid request.');
    }
    $action = $_POST['action'] ?? '';
    $id     = (int) ($_POST['id'] ?? 0);

    if ($action === 'delete') {
        $stmt = $mysqli->prepare('DELETE FROM user_notes WHERE id = ? AND user_id = ?');
        $stmt->bind_param('ii', $id, $userId);
        $stmt->execute();
        $_SESSION['flash_success'] = 'Note deleted.';
        header('Location: notes.php');
        exit;
    }

    if ($action === 'add' || $action === 'update') {
        $form['title']   = trim($_POST['title'] ?? '');
        $form['content'] = clean_note_html($_POST['content'] ?? '');
        $textLen = mb_strlen(note_plain_text($form['content']));

        if ($textLen === 0) {
            $errors[] = 'Please write something in your note.';
        }
        if (strlen($form['content']) > NOTE_HTML_MAX) {
            $errors[] = 'This note has too much formatting. Please shorten it.';
        }
        if (mb_strlen($form['title']) > NOTE_TITLE_MAX) {
            $errors[] = 'Title must be ' . NOTE_TITLE_MAX . ' characters or fewer.';
        }
        if ($textLen > NOTE_CONTENT_MAX) {
            $errors[] = 'A note can be at most ' . number_format(NOTE_CONTENT_MAX) . ' characters. Yours is '
                      . number_format($textLen) . '.';
        }

        if (!$errors) {
            if ($action === 'add') {
                $stmt = $mysqli->prepare(
                    'INSERT INTO user_notes (user_id, title, content, created_at, updated_at)
                     VALUES (?, ?, ?, NOW(), NOW())'
                );
                $stmt->bind_param('iss', $userId, $form['title'], $form['content']);
                $stmt->execute();
                $_SESSION['flash_success'] = 'Note saved.';
            } else {
                $stmt = $mysqli->prepare(
                    'UPDATE user_notes SET title = ?, content = ?, updated_at = NOW()
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->bind_param('ssii', $form['title'], $form['content'], $id, $userId);
                $stmt->execute();
                $_SESSION['flash_success'] = 'Note updated.';
            }
            header('Location: notes.php');
            exit;
        }

        // Validation failed: keep what the user typed
        if ($action === 'update') $editing = ['id' => $id];
    }
}

// ---------- Load a note for editing (?edit=ID) ----------
if (!$editing && isset($_GET['edit'])) {
    $stmt = $mysqli->prepare('SELECT * FROM user_notes WHERE id = ? AND user_id = ?');
    $eid = (int) $_GET['edit'];
    $stmt->bind_param('ii', $eid, $userId);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
    if ($editing) {
        $form['title']   = (string) $editing['title'];
        $form['content'] = note_is_rich($editing['content'])
            ? clean_note_html($editing['content'])
            : nl2br(e($editing['content']));
    }
}

// ---------- Fetch this user's notes (optional search) ----------
$q = trim($_GET['q'] ?? '');
if ($q !== '') {
    $like = '%' . $q . '%';
    $stmt = $mysqli->prepare(
        'SELECT * FROM user_notes WHERE user_id = ? AND (title LIKE ? OR content LIKE ?)
         ORDER BY updated_at DESC, id DESC'
    );
    $stmt->bind_param('iss', $userId, $like, $like);
} else {
    $stmt = $mysqli->prepare('SELECT * FROM user_notes WHERE user_id = ? ORDER BY updated_at DESC, id DESC');
    $stmt->bind_param('i', $userId);
}
$stmt->execute();
$notes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$pageTitle = 'Notes';
require 'includes/header.php';
?>
<style>
  .note-title{font-size:1.15rem;font-weight:700;margin:0 0 4px;word-break:break-word}
  .note-body{word-break:break-word;margin:8px 0}
  .note-body p{margin:0 0 .6em}
  .note-body ul,.note-body ol{margin:0 0 .6em 1.4em;padding:0}
  .note-body blockquote{margin:0 0 .6em;padding-left:12px;border-left:3px solid #ccc;color:#555}
  .note-body pre{background:#f4f4f4;padding:8px;border-radius:6px;overflow:auto}
  .note-body a{word-break:break-all}
  .note-editor .note-editable{background:#fff}
  .note-date{color:#666;font-size:.85rem}
  .row-actions{display:flex;gap:8px;margin-top:10px}
  .row-actions form{margin:0}
  .search{display:flex;gap:8px}
  .search input{margin:0}
  .counter{color:#666;font-size:.85rem;margin:-8px 0 12px;text-align:right}
  .counter.over{color:#991b1b;font-weight:600}
</style>

<div class="card">
  <h2 style="margin-top:0"><?= $editing ? 'Edit note' : 'New note' ?></h2>
  <?php foreach ($errors as $err): ?><div class="msg err"><?= e($err) ?></div><?php endforeach; ?>
  <form method="post" action="notes.php" id="note-form">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="<?= $editing ? 'update' : 'add' ?>">
    <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>

    <label for="note-title">Title (optional)</label>
    <input type="text" id="note-title" name="title" maxlength="<?= NOTE_TITLE_MAX ?>" value="<?= e($form['title']) ?>">

    <label for="note-content">Note *</label>
    <textarea id="note-content" name="content" rows="6" placeholder="Write your note here..."><?= e($form['content']) ?></textarea>
    <div class="counter" id="counter" data-max="<?= NOTE_CONTENT_MAX ?>"></div>

    <button type="submit"><?= $editing ? 'Save changes' : 'Save note' ?></button>
    <?php if ($editing): ?><a class="btn alt" href="notes.php">Cancel</a><?php endif; ?>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0">My notes (<?= count($notes) ?>)</h2>
  <form method="get" class="search">
    <input type="text" name="q" placeholder="Search my notes..." value="<?= e($q) ?>">
    <button type="submit">Search</button>
    <?php if ($q !== ''): ?><a class="btn alt" href="notes.php">Clear</a><?php endif; ?>
  </form>
</div>

<?php if (empty($notes)): ?>
  <div class="card"><?= $q !== '' ? 'No notes match your search.' : 'You have no notes yet. Write your first one above.' ?></div>
<?php endif; ?>

<?php foreach ($notes as $n): ?>
  <div class="card">
    <?php if ($n['title'] !== ''): ?><div class="note-title"><?= e($n['title']) ?></div><?php endif; ?>
    <div class="note-date">
      <?= e(date('M j, Y g:i A', strtotime($n['updated_at']))) ?>
      <?php if ($n['updated_at'] !== $n['created_at']): ?>(edited)<?php endif; ?>
    </div>
    <div class="note-body"><?= note_render($n['content']) ?></div>
    <div class="row-actions">
      <a class="btn alt" href="notes.php?edit=<?= (int) $n['id'] ?>">Edit</a>
      <form method="post" action="notes.php" class="js-delete">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
        <button type="submit" style="background:#b91c1c">Delete</button>
      </form>
    </div>
  </div>
<?php endforeach; ?>

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/summernote@0.9.0/dist/summernote-lite.min.css">
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/summernote@0.9.0/dist/summernote-lite.min.js"></script>
<script>
(function () {
  var $note = $('#note-content');
  var counter = document.getElementById('counter');
  var max = parseInt(counter.dataset.max, 10);

  function textLength(html) {
    return $('<div>').html(html).text().replace(/\u00a0/g, ' ').trim().length;
  }
  function updateCounter(html) {
    var n = textLength(html);
    counter.textContent = n.toLocaleString() + ' / ' + max.toLocaleString();
    counter.classList.toggle('over', n > max);
  }

  $note.summernote({
    height: 220,
    placeholder: 'Write your note here...',
    styleTags: ['p', 'h3', 'h4', 'blockquote', 'pre'],
    toolbar: [
      ['style', ['style']],
      ['font', ['bold', 'italic', 'underline', 'strikethrough', 'clear']],
      ['para', ['ul', 'ol']],
      ['insert', ['link']]
    ],
    callbacks: {
      onChange: function (contents) { updateCounter(contents); },
      // Paste as plain text so no outside formatting or images sneak in
      onPaste: function (e) {
        var text = (e.originalEvent || e).clipboardData.getData('text/plain');
        e.preventDefault();
        document.execCommand('insertText', false, text);
      }
    }
  });
  updateCounter($note.summernote('code'));

  // Make sure the latest editor content is sent
  document.getElementById('note-form').addEventListener('submit', function () {
    $note.val($note.summernote('code'));
  });

  // Confirm before deleting
  document.querySelectorAll('form.js-delete').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      if (!confirm('Delete this note? This cannot be undone.')) ev.preventDefault();
    });
  });
})();
</script>
<?php require 'includes/footer.php'; ?>
