<?php
/**
 * Reads the posts of the Game Catalog bulk bar and the pricing group forms and turns them into the review page,
 * or applies the ticked changes. Called by admin_catalog.php after the administrator check and the CSRF check.
 * Each function returns array(html => review text or '', flash => null or array(type, messages)).
 */
require_once __DIR__ . '/bulk_view.php';

/** The games a bulk button means, worked out on the server from the scope the administrator chose. */
function bulk_post_ids(mysqli $db, string $prefix, array $post): array
{
    $search = trim((string)($post['q'] ?? ''));
    $status = in_array($post['status'] ?? '', array('published', 'draft'), true) ? (string)$post['status'] : '';
    $filtered = array_column(catalog_admin_game_list($db, $prefix, $search, $status), 'home_cfg_id');
    return bulk_resolve_scope(
        (string)($post['scope'] ?? 'selected'),
        (array)($post['checked'] ?? array()),
        (array)($post['page_ids'] ?? array()),
        $filtered,
        bulk_actions_all_ids($db, $prefix)
    );
}

/** The review page for a pressed bulk button. */
function bulk_post_preview(mysqli $db, string $prefix, string $csrf, array $post): array
{
    $action = (string)($post['bulk_action'] ?? '');
    if (!array_key_exists($action, bulk_action_names())) {
        return array('html' => '', 'flash' => array('err', array('Unknown bulk action.')));
    }
    $ids = bulk_post_ids($db, $prefix, $post);
    if (!$ids) {
        return array('html' => '', 'flash' => array('err', array('No games are in the chosen scope. Tick some games, or choose all games shown.')));
    }
    $scope = bulk_scope_label((string)($post['scope'] ?? 'selected'), count($ids));
    $hidden = array('csrf' => $csrf, 'q' => (string)($post['q'] ?? ''), 'status' => (string)($post['status'] ?? ''), 'scope' => bulk_scope_name((string)($post['scope'] ?? '')));
    $mode = price_assign_mode_name((string)($post['mode'] ?? ''));
    return array('html' => bulk_actions_render_review($db, $prefix, $action, $ids, $mode, $scope, $hidden), 'flash' => null);
}

/** Applies a posted review form. */
function bulk_post_apply(mysqli $db, string $prefix, array $post, string $admin): array
{
    $result = bulk_actions_apply($db, $prefix, (string)($post['bulk_action'] ?? ''), $post, $admin);
    if ($result['error'] !== '') {
        return array('html' => '', 'flash' => array('err', array($result['error'])));
    }
    $messages = array($result['applied'] . ' change(s) applied.');
    if ($result['rejected']) {
        $messages[] = count($result['rejected']) . ' ticked change(s) were NOT applied:';
        $messages = array_merge($messages, array_slice($result['rejected'], 0, 20));
    }
    return array('html' => '', 'flash' => array($result['rejected'] ? 'err' : 'ok', $messages));
}

/** Saves, restores or deletes a pricing group, or puts a game in a group. Returns array(type, messages). */
function bulk_post_group(mysqli $db, string $prefix, string $action, array $post): array
{
    $groupId = (int)($post['group_id'] ?? 0);
    if ($action === 'assign_game_group') {
        $game = catalog_admin_game($db, $prefix, (int)($post['home_cfg_id'] ?? 0));
        $error = $game === null ? 'That game was not found.' : price_group_store_assign($db, $prefix, (string)$game['game_key'], $groupId);
        return array($error === '' ? 'ok' : 'err', array($error === '' ? 'The pricing group of the game was saved.' : $error));
    }
    if ($action === 'restore_price_group') {
        $error = price_group_store_restore($db, $prefix, $groupId);
        return array($error === '' ? 'ok' : 'err', array($error === '' ? 'The group uses the inherited defaults again.' : $error));
    }
    if ($action === 'delete_price_group') {
        $error = price_group_store_delete($db, $prefix, $groupId);
        return array($error === '' ? 'ok' : 'err', array($error === '' ? 'The pricing group was deleted.' : $error));
    }
    $read = price_group_read_post($post);
    $error = $read['ok'] ? price_group_store_save($db, $prefix, $groupId, $read['values']) : $read['error'];
    return array($error === '' ? 'ok' : 'err', array($error === '' ? 'The pricing group was saved.' : $error));
}
