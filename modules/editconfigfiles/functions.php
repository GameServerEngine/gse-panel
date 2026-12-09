<?php

function getFilesInXML($files)
{
    $values = array();

    if (isset($files->file)) {
        foreach ($files->file as $file) {
            if ((string)$file == false) {
                continue;
            }

            $values[] = array(
                'name'            =>    (string)$file,
                'description'    =>    $file['description'],
                'path'            =>    (string)$file
            );
        }
    }
    
    return $values;
}

/**
 * The path of a declared configuration file on the agent, or '' with the reason in $error.
 * $server_home needs its game_root (see with_game_root).
 */
function editconfigfiles_remote_path(array $server_home, $file, &$error = '')
{
    require_once 'includes/game_path_helpers.php';
    $path = resolve_game_payload_path($server_home, $file, $error, true);
    return $path === false ? '' : $path;
}

/**
 * Which of the declared files are not on the server yet: array(path => true). Empty when the agent is
 * offline or the folder is invalid, so the list still shows every file.
 */
function editconfigfiles_missing_files(array $server_home, $server_xml, array $files)
{
    require_once 'includes/lib_remote.php';
    $missing = array();
    $path_error = '';
    $server_home = with_game_root($server_home, $server_xml, $path_error);
    if ($server_home === false) {
        return $missing;
    }
    $remote = new RemoteLibrary($server_home['agent_ip'], $server_home['agent_port'], $server_home['encryption_key'], $server_home['timeout']);
    if ($remote->status_chk() !== 1) {
        return $missing;
    }
    foreach ($files as $file) {
        $remote_file = editconfigfiles_remote_path($server_home, $file['path']);
        if ($remote_file !== '' && $remote->rfile_exists($remote_file) != 1) {
            $missing[$file['path']] = true;
        }
    }
    return $missing;
}
