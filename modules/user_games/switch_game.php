<?php
/*
 * Change game page (Edit game server > Change game type), for the server's owner and admins.
 * Shows what a change would do (paid time, disk), starts it, then shows its progress.
 * The work itself is in game_switch.php.
 */
require_once __DIR__ . '/game_switch.php';

function switch_game_h($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function switch_game_state_text($state)
{
    $texts = array(
        'queued' => 'Stopping the server and starting the backup of the current game',
        'backing_up' => 'Backing up the current game (only changes since its last backup are uploaded)',
        'installing' => 'Installing the new game',
        'restoring' => 'Putting back your saved files of this game',
        'done' => 'Finished',
        'failed' => 'Stopped before anything changed',
        'rolled_back' => 'The new game could not be installed, so the old game was put back',
    );
    return isset($texts[$state]) ? $texts[$state] : $state;
}

function exec_module()
{
    global $db;
    $home_id = isset($_REQUEST['home_id']) ? (int)$_REQUEST['home_id'] : 0;
    $is_admin = $db->isAdmin($_SESSION['user_id']);
    $home = $is_admin ? $db->getGameHome($home_id) : $db->getUserGameHome($_SESSION['user_id'], $home_id);
    if (empty($home) || (!$is_admin && (int)$home['user_id_main'] !== (int)$_SESSION['user_id'])) {
        print_failure('Only the owner of this game server can change its game.');
        return;
    }
    $home = $db->getGameHome($home_id);
    $back = '?m=user_games&amp;p=edit&amp;home_id=' . $home_id;
    echo '<h2>Change the game of ' . switch_game_h($home['home_name']) . '</h2>';
    echo '<p><a href="' . $back . '">&lt;&lt; Back to the server settings</a></p>';

    // A change in progress: move it on and show where it is.
    $open = game_switch_open_for_home($home_id);
    if ($open !== NULL) {
        game_switch_advance((int)$open['switch_id']);
        $open = game_switch_row((int)$open['switch_id']);
    }
    if ($open !== NULL && in_array($open['state'], game_switch_open_states(), TRUE)) {
        $new_cfg = $db->getGameCfg((int)$open['new_home_cfg_id']);
        echo '<meta http-equiv="refresh" content="15">';
        echo '<div class="info"><p><strong>Changing to ' . switch_game_h($new_cfg ? $new_cfg['game_name'] : '') . '.</strong></p>';
        echo '<p>' . switch_game_h(switch_game_state_text($open['state'])) . ' &hellip;</p>';
        echo '<p>Started ' . switch_game_h(date('Y-m-d H:i', (int)$open['created_at'])) . '. This page updates by itself; you can also leave it, the change goes on.</p></div>';
        return;
    }

    $last = game_switch_latest_for_home($home_id);
    if ($last !== NULL && (int)$last['finished_at'] > time() - 7 * 86400) {
        $ok = $last['state'] === 'done';
        $text = switch_game_state_text($last['state']) . ' (' . date('Y-m-d H:i', (int)$last['finished_at']) . '). ' . $last['message'];
        if ($ok)
            print_success(switch_game_h($text));
        else
            print_failure(switch_game_h($text));
    }

    $choices = game_switch_choices($home, $is_admin);
    if (empty($choices)) {
        echo '<p>No other games are offered at this server\'s location.</p>';
        return;
    }
    $new_cfg_id = isset($_REQUEST['new_cfg']) ? (int)$_REQUEST['new_cfg'] : 0;
    $slots = isset($_REQUEST['slots']) ? (int)$_REQUEST['slots'] : 0;

    // Start the change.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_switch'])) {
        if (!restic_csrf_ok()) {
            print_failure('Your form expired. Please try again.');
        } elseif (trim((string)($_POST['confirm_text'] ?? '')) !== 'CHANGE') {
            print_failure('Type CHANGE in the box to confirm.');
        } else {
            $quote = game_switch_quote($home, $new_cfg_id, $slots, $is_admin);
            list($ok, $result) = game_switch_start($home, $quote, (int)$_SESSION['user_id'], $is_admin, !empty($_POST['use_saved']));
            if ($ok) {
                echo '<meta http-equiv="refresh" content="0;url=?m=user_games&amp;p=switch&amp;home_id=' . $home_id . '">';
                print_success('The game change has started.');
                return;
            }
            print_failure(switch_game_h($result));
        }
    }

    echo '<p>Current game: <strong>' . switch_game_h($home['game_name']) . '</strong></p>';
    echo '<form method="get" action="home.php">';
    echo '<input type="hidden" name="m" value="user_games"><input type="hidden" name="p" value="switch"><input type="hidden" name="home_id" value="' . $home_id . '">';
    echo '<p><label>New game <select name="new_cfg">';
    foreach ($choices as $c) {
        $sel = $c['home_cfg_id'] === $new_cfg_id ? ' selected' : '';
        echo '<option value="' . $c['home_cfg_id'] . '"' . $sel . '>' . switch_game_h($c['game_name']) . ($c['offer'] === NULL ? ' (not in the store here)' : '') . '</option>';
    }
    echo '</select></label> ';
    echo '<label>Slots <input type="number" name="slots" min="1" max="1000" value="' . ($slots > 0 ? $slots : '') . '" placeholder="same" style="width:6em"></label> ';
    echo '<button type="submit">Check</button></p></form>';

    if ($new_cfg_id <= 0)
        return;
    $quote = game_switch_quote($home, $new_cfg_id, $slots, $is_admin);
    echo '<h3>' . switch_game_h(isset($quote['game_name']) ? $quote['game_name'] : 'New game') . '</h3><ul>';
    if (isset($quote['slots']))
        echo '<li>Slots: ' . (int)$quote['slots'] . (isset($quote['slot_min']) ? ' (this game allows ' . (int)$quote['slot_min'] . ' to ' . (int)$quote['slot_max'] . ')' : '') . '</li>';
    if (!empty($quote['priced'])) {
        $period_word = array('daily' => 'day', 'monthly' => 'month', 'yearly' => 'year');
        echo '<li>New price: ' . number_format($quote['new_unit_price'], 2) . ' per ' . $period_word[$quote['period']] . ' (now ' . number_format(billing_locked_period_price($quote['old_daily'], 'day', $quote['period']), 2) . ')</li>';
        $diff = (int)$quote['new_end_ts'] - (int)$quote['old_end_ts'];
        echo '<li>Your paid time keeps its value. It ends <strong>' . date('Y-m-d H:i', (int)$quote['new_end_ts']) . '</strong> instead of ' . date('Y-m-d H:i', (int)$quote['old_end_ts'])
            . ' (' . ($diff >= 0 ? '+' : '') . switch_game_h(game_switch_span_text($diff)) . ').</li>';
    } elseif (!empty($quote['order_id'])) {
        echo '<li>Your paid time does not change.</li>';
    }
    if (isset($quote['free_kb']))
        echo '<li>Disk: ' . sprintf('%.1f GB free, about %.1f GB needed for the new game while the old one is still kept.', $quote['free_kb'] / 1048576, $quote['need_kb'] / 1048576) . '</li>';
    echo '<li>Your current game is backed up first and kept until you change back to it or the server is deleted. It does not use one of your ' . RESTIC_CUSTOMER_LIMIT . ' backups.</li>';
    echo '<li>The new game is installed fresh. The old files are deleted only after the new game has installed; if the install fails, the old game comes back as it was.</li>';
    if (!$is_admin)
        echo '<li>You can change the game once a day.</li>';
    echo '</ul>';

    if (!empty($quote['errors'])) {
        foreach ($quote['errors'] as $e)
            print_failure(switch_game_h($e));
        return;
    }
    echo '<form method="post" action="?m=user_games&amp;p=switch&amp;home_id=' . $home_id . '">';
    echo '<input type="hidden" name="restic_csrf" value="' . switch_game_h(restic_csrf_token()) . '">';
    echo '<input type="hidden" name="new_cfg" value="' . (int)$new_cfg_id . '"><input type="hidden" name="slots" value="' . (int)$quote['slots'] . '">';
    if (is_array($quote['saved'])) {
        echo '<p><label><input type="checkbox" name="use_saved" value="1" checked style="width:auto"> Put back my files from when this server last ran this game ('
            . switch_game_h(date('Y-m-d H:i', (int)$quote['saved']['created_at'])) . ') instead of a fresh install</label></p>';
    }
    echo '<p>The server stops now and is offline until the new game is installed. Type CHANGE to confirm: ';
    echo '<input type="text" name="confirm_text" autocomplete="off" style="width:8em"> ';
    echo '<button type="submit" name="confirm_switch" value="1">Change the game</button></p></form>';
}
