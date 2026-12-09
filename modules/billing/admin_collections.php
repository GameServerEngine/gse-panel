<?php
if (session_status() === PHP_SESSION_NONE) { session_name('gameserverpanel_web'); session_start(); }
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/includes/action_security.php';
require_once __DIR__ . '/includes/catalog_storefront.php';
require_once __DIR__ . '/includes/catalog_collections.php';

function col_h($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$db = isset($db_host, $db_user, $db_pass, $db_name)
    ? @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null)
    : false;
if (!$db) { echo '<div class="failure billing-admin-failure">Billing admin: database connection failed.</div>'; return; }
mysqli_set_charset($db, 'utf8mb4');
$p = isset($table_prefix) ? $table_prefix : '';
$csrfKey = 'billing_admin_collections_csrf';
$csrf = billing_action_csrf_token($csrfKey);
$msg = '';
collections_ensure_tables($db, $p);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!billing_action_validate_csrf($_POST['csrf'] ?? '', $csrfKey)) {
        $msg = 'Invalid security token. Reload the page and try again.';
    } else {
        $act = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['collection_id'] ?? 0);
        if ($act === 'save') {
            $saved = collections_save($db, $p, $id, (string)($_POST['name'] ?? ''), (array)($_POST['games'] ?? array()), !empty($_POST['enabled']) ? 1 : 0);
            $msg = $saved > 0 ? 'Collection saved.' : 'A name is required.';
            if ($saved > 0) { $_GET['edit'] = $saved; }
        } elseif ($act === 'delete' && $id > 0) {
            collections_delete($db, $p, $id);
            $msg = 'Collection deleted.';
            unset($_GET['edit']);
        }
    }
}

$games = catalog_load_enabled_games($db, $p);
$collections = collections_load($db, $p, false);
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$newForm = isset($_GET['new']);
$edit = null;
foreach ($collections as $c) { if ($c['collection_id'] === $editId) { $edit = $c; } }
if ($newForm) { $edit = array('collection_id' => 0, 'name' => '', 'enabled' => 1, 'games' => array()); }
$base = '?' . http_build_query(array_diff_key($_GET, array('edit' => 1, 'new' => 1)));
mysqli_close($db);
?>
<h2>Collections</h2>
<p class="muted">A collection is a named set of games, for example "Free to Play" or "Classic Gameservers". Each enabled collection appears on the order page as a checkbox in the Filter box, below the locations. Customers tick the ones they want to see; with nothing ticked every game is shown.</p>
<?php if ($msg !== '') { echo '<p><b>' . col_h($msg) . '</b></p>'; } ?>
<table>
<tr><th>Collection</th><th>Games</th><th>Shown on order page</th><th>Actions</th></tr>
<?php foreach ($collections as $c) { ?>
<tr><td><?php echo col_h($c['name']); ?></td><td><?php echo count($c['games']); ?></td><td><?php echo $c['enabled'] ? 'yes' : 'no'; ?></td>
<td><a href="<?php echo col_h($base . '&edit=' . $c['collection_id']); ?>">Edit</a>
<form method="post" style="display:inline" onsubmit="return confirm('Delete this collection?');">
<input type="hidden" name="csrf" value="<?php echo col_h($csrf); ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="collection_id" value="<?php echo (int)$c['collection_id']; ?>"><button type="submit">Delete</button></form></td></tr>
<?php } ?>
<?php if (empty($collections)) { echo '<tr><td colspan="4">No collections yet.</td></tr>'; } ?>
</table>
<?php if (!$edit) { ?>
<p><a href="<?php echo col_h($base . '&new=1'); ?>"><b>+ Add a collection</b></a></p>
<?php } else { ?>
<h3><?php echo $edit['collection_id'] ? 'Edit collection' : 'Add collection'; ?></h3>
<form method="post">
<input type="hidden" name="csrf" value="<?php echo col_h($csrf); ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="collection_id" value="<?php echo (int)$edit['collection_id']; ?>">
<p><input type="text" name="name" value="<?php echo col_h($edit['name']); ?>" placeholder="Collection name, for example Free to Play" required style="width:320px">
<label><input type="checkbox" name="enabled" value="1" <?php echo $edit['enabled'] ? 'checked' : ''; ?>> Show on order page</label></p>
<p>Games in this collection:
<input type="text" id="colFilter" placeholder="Filter the list" style="margin-left:10px"> <a href="#" id="colAll">Tick all shown</a> | <a href="#" id="colNone">Clear all</a></p>
<div id="colList" style="max-height:340px;overflow:auto;border:1px solid #888;padding:8px;columns:3 220px">
<?php foreach ($games as $g) { $gid = (int)$g['home_cfg_id']; $nm = (string)($g['display_name'] ?? $g['game_name']); ?>
<label style="display:block;break-inside:avoid" data-n="<?php echo col_h(strtolower($nm)); ?>"><input type="checkbox" name="games[]" value="<?php echo $gid; ?>" <?php echo in_array($gid, $edit['games'], true) ? 'checked' : ''; ?>> <?php echo col_h($nm); ?></label>
<?php } ?>
</div>
<p><button type="submit">Save collection</button> <a href="<?php echo col_h($base); ?>">Cancel</a></p>
</form>
<script>
(function(){
  var f=document.getElementById('colFilter'), L=document.getElementById('colList');
  function rows(){return L.querySelectorAll('label');}
  f.addEventListener('input',function(){var t=f.value.toLowerCase();rows().forEach(function(r){r.style.display=r.getAttribute('data-n').indexOf(t)===-1?'none':'block';});});
  document.getElementById('colAll').addEventListener('click',function(e){e.preventDefault();rows().forEach(function(r){if(r.style.display!=='none')r.querySelector('input').checked=true;});});
  document.getElementById('colNone').addEventListener('click',function(e){e.preventDefault();rows().forEach(function(r){r.querySelector('input').checked=false;});});
})();
</script>
<?php } ?>
