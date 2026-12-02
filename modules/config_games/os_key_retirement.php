<?php
/*
 * Game keys and XML names carry no operating system. Older installs imported a second
 * config_homes row per OS (arma3_linux64, arma3_win64) next to the plain one (arma3).
 * This moves everything that points at those rows onto the plain row, then deletes them.
 * Safe to run again: with no OS-named rows it does nothing.
 */

function os_key_table_exists(mysqli $c, $table)
{
	$r = $c->query("SHOW TABLES LIKE '" . $c->real_escape_string($table) . "'");
	return $r && $r->num_rows > 0;
}

function os_key_has_column(mysqli $c, $table, $column)
{
	$r = $c->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "` LIKE '" . $c->real_escape_string($column) . "'");
	return $r && $r->num_rows > 0;
}

/**
 * @return array ('retired' => rows removed, 'moved' => rows repointed, 'errors' => list)
 */
function retire_os_game_keys(mysqli $c, $prefix)
{
	$out = array('retired' => 0, 'moved' => 0, 'errors' => array());
	$ch = "`{$prefix}config_homes`";
	$re = '(win|linux)(32|64)?$';

	$stale = array();
	$r = $c->query("SELECT home_cfg_id, home_cfg_file FROM $ch WHERE game_key REGEXP '$re'");
	if (!$r) {
		$out['errors'][] = $c->error;
		return $out;
	}
	while ($row = $r->fetch_assoc()) {
		$stale[(int)$row['home_cfg_id']] = $row['home_cfg_file'];
	}

	// Pair every OS-named row with the plain row for the same XML file.
	$pairs = array();
	foreach ($stale as $id => $file) {
		$t = $c->query("SELECT MIN(home_cfg_id) FROM $ch WHERE home_cfg_file='" . $c->real_escape_string($file) . "' AND game_key NOT REGEXP '$re'");
		$twin = $t ? (int)$t->fetch_row()[0] : 0;
		if ($twin > 0) {
			$pairs[$id] = $twin;
		} else {
			$out['errors'][] = "No plain game key for $file; home_cfg_id $id kept.";
		}
	}
	if (!$pairs) {
		return $out;
	}

	$run = function ($sql) use ($c) {
		if (!$c->query($sql)) {
			throw new Exception($c->error . ' in ' . substr($sql, 0, 120));
		}
		return $c->affected_rows;
	};
	$exists = function ($t) use ($c, $prefix) {
		return os_key_table_exists($c, $prefix . $t);
	};

	$c->begin_transaction();
	try {
		foreach ($pairs as $old => $new) {
			if ($exists('server_homes')) {
				$out['moved'] += $run("UPDATE `{$prefix}server_homes` SET home_cfg_id=$new WHERE home_cfg_id=$old");
			}

			// Mods: map by mod_key, move references, drop the duplicate mods.
			$cm = "{$prefix}config_mods";
			$mods = $c->query("SELECT s.mod_cfg_id old_id, (SELECT MIN(t.mod_cfg_id) FROM `$cm` t WHERE t.home_cfg_id=$new AND t.mod_key=s.mod_key) new_id FROM `$cm` s WHERE s.home_cfg_id=$old");
			$modRows = array();
			while ($m = $mods->fetch_assoc()) {
				$modRows[] = $m;
			}
			foreach ($modRows as $m) {
				$oldId = (int)$m['old_id'];
				if ($m['new_id'] === null) {
					$out['moved'] += $run("UPDATE `$cm` SET home_cfg_id=$new WHERE mod_cfg_id=$oldId");
					continue;
				}
				foreach (array('billing_services_retired', 'game_mods', 'rcon_presets') as $t) {
					if ($exists($t) && os_key_has_column($c, $prefix . $t, 'mod_cfg_id')) {
						$out['moved'] += $run("UPDATE `{$prefix}$t` SET mod_cfg_id=" . (int)$m['new_id'] . " WHERE mod_cfg_id=$oldId");
					}
				}
				$run("DELETE FROM `$cm` WHERE mod_cfg_id=$oldId");
			}

			// Offers: the OS-named row is the one that was sold and carries the orders.
			// Keep it, move what pointed at the plain row's duplicate onto it, drop the duplicate.
			$co = "{$prefix}catalog_offer";
			if ($exists('catalog_offer')) {
				$dups = $c->query("SELECT t.offer_id twin_offer, s.offer_id old_offer FROM `$co` s JOIN `$co` t ON t.home_cfg_id=$new AND t.remote_server_id<=>s.remote_server_id WHERE s.home_cfg_id=$old");
				$dupRows = array();
				while ($d = $dups->fetch_assoc()) {
					$dupRows[] = $d;
				}
				foreach ($dupRows as $d) {
					foreach (array('billing_invoices', 'billing_orders', 'catalog_order_price', 'catalog_tier', 'placement_hold', 'placement_profile') as $t) {
						if ($exists($t)) {
							$run("UPDATE `{$prefix}$t` SET offer_id=" . (int)$d['old_offer'] . " WHERE offer_id=" . (int)$d['twin_offer']);
						}
					}
					$run("DELETE FROM `$co` WHERE offer_id=" . (int)$d['twin_offer']);
				}
				$out['moved'] += $run("UPDATE `$co` SET home_cfg_id=$new WHERE home_cfg_id=$old");
			}

			// Catalog text and artwork: one row per game, keep the one that was shown.
			if ($exists('catalog_game')) {
				$cg = "{$prefix}catalog_game";
				$has = $c->query("SELECT 1 FROM `$cg` WHERE home_cfg_id=$old");
				if ($has && $has->num_rows) {
					$run("DELETE FROM `$cg` WHERE home_cfg_id=$new");
					$out['moved'] += $run("UPDATE `$cg` SET home_cfg_id=$new WHERE home_cfg_id=$old");
				}
			}

			// Placement alerts are raised again by the placement check.
			if ($exists('placement_alert')) {
				$run("DELETE FROM `{$prefix}placement_alert` WHERE home_cfg_id=$old");
			}

			foreach (array('billing_services_retired', 'addons', 'server_content_workshop') as $t) {
				if ($exists($t)) {
					$out['moved'] += $run("UPDATE `{$prefix}$t` SET home_cfg_id=$new WHERE home_cfg_id=$old");
				}
			}

			$out['retired'] += $run("DELETE FROM $ch WHERE home_cfg_id=$old");
		}
		$c->commit();
	} catch (Throwable $e) {
		$c->rollback();
		$out['retired'] = 0;
		$out['moved'] = 0;
		$out['errors'][] = 'OS game keys not retired, nothing changed: ' . $e->getMessage();
	}
	return $out;
}
