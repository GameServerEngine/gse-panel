-- Dump fixture: only INSERT lines of the two tables matter; other tables are ignored.
INSERT INTO `ogp_config_mods` (`mod_cfg_id`, `home_cfg_id`, `def_precmd`, `def_postcmd`) VALUES (2,1,'./steamcmd.sh +app_update 740 validate +quit\n','NULL'),(4,1,NULL,'chmod +x server');
INSERT INTO `ogp_game_mods` (`mod_id`, `home_id`, `precmd`, `postcmd`) VALUES (10,7,'wget http://x.invalid/a.zip\nunzip a.zip\nrm -rf it''s','');
INSERT INTO `ogp_users` (`user_id`, `users_login`) VALUES (1,'wget curl rm -rf');
