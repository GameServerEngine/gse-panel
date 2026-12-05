# Task

Install GameDig as a tool alongside LGSL and GameQ so the CLI can get a live server status.

## User Request

Use GameDig as an installed tool. Mods (DayZ Mod, Epoch, CS, Half-Life, Quake mods) just run on their base game, so they need no check of their own.

## Problem

Query port is known per game XML, but only LGSL and GameQ were available; 16 XMLs have no query.

## Root Cause

GameDig is a Node.js library, not present in the PHP panel.

## Repositories Inspected

gse-panel (protocol, includes, scripts, modules/config_games).

## Changes

protocol/gamedig/*, protocol/query.php, scripts/gamedig_status.php, includes/tests/gamedig_query_test.php, CHANGELOG.md, docs.

## Verification

php includes/tests/gamedig_query_test.php: all passed. Real server per family not yet tried.
