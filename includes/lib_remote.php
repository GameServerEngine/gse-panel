<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
 *
 *
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
 */

require_once(__DIR__ . "/../Crypt/XXTEA.php");
require_once(__DIR__ . "/diagnostics/contract.php");
require_once(__DIR__ . "/execution_backend.php");

if (!defined('XMLRPC_READY')) {
	if (!function_exists('xmlrpc_encode_request') || !function_exists('xmlrpc_decode')) {
		$message = "GSP requires the PHP xmlrpc extension for agent communication.\n".
		           "Install the php-xmlrpc package for your PHP version (example: sudo apt install php8.3-xmlrpc on Ubuntu 24.04 or use PECL).\n".
		           "See https://www.php.net/manual/en/book.xmlrpc.php for installation instructions.";
		if (PHP_SAPI === 'cli') {
			fwrite(STDERR, $message . PHP_EOL);
		} else {
			if (!headers_sent()) {
				header('Content-Type: text/plain; charset=UTF-8', true, 500);
			}
			echo nl2br(htmlentities($message ?? '', ENT_QUOTES, 'UTF-8'));
		}
		exit(1);
	}
	define('XMLRPC_READY', true);
}

// Screen type for servers
define("SCREEN_TYPE_HOME","HOME");
define("SCREEN_TYPE_UPDATE","UPDATE");

define("AGENT_ERROR_NOT_EXECUTABLE",-13);

// An XML-RPC fault (the agent's Perl code died) decodes to an array with faultCode and faultString.
function remote_reply_is_fault($response)
{
	return is_array($response) && isset($response['faultString']);
}

function remote_reply_fault_text($response)
{
	$text = is_scalar($response['faultString']) ? (string)$response['faultString'] : 'unknown fault';
	return 'Agent error: ' . trim($text);
}

class RemoteLibrary
{
	private $port;
	private $host;
	private $encryption_key;
	private $enc;
	private $timeout;

	public function __construct($host,$port,$encryption_key,$timeout = 5)
	{
		$this->host = $host;
		$this->port = $port;
		$this->encryption_key = $encryption_key;
		$this->enc = new Crypt_XXTEA();
		$this->enc->setKey($this->encryption_key);
		$this->timeout = $timeout;
	}

	public function __destruct()
	{
	}

	// Text of the last agent fault, or '' when the last reply was not a fault.
	private $last_fault_text = '';

	// Sends the request and cleans up the reply.
	// A fault is logged and returned as NULL, the same as "agent not reachable".
	// Every caller already handles NULL, so none of them gets an array in explode().
	protected function sendRequest($request)
	{
		$reply = $this->postRequest($request);
		$this->last_fault_text = '';
		if (remote_reply_is_fault($reply)) {
			$this->last_fault_text = remote_reply_fault_text($reply);
			$this->log_fault($this->last_fault_text);
			return NULL;
		}
		return $reply;
	}

	private function log_fault($text)
	{
		error_log('RemoteLibrary ' . $this->host . ':' . $this->port . ' ' . $text);
		global $db;
		if (is_object($db) && method_exists($db, 'logger')) {
			$db->logger($text);
		}
	}

	protected function postRequest($request)
	{
		$context = stream_context_create
			(array('http' => array
			(
				'method' => "POST",
				'header' => "Content-Type: text/xml",
				'content' => $request,
				'timeout' => $this->timeout
			)));

		$status = @file_get_contents("http://".$this->host.":".$this->port."/RPC2", false, $context);
		return xmlrpc_decode($status);
	}

	private function encryptParam($param)
	{
		$param = base64_encode((string)$param);
		$param = $this->enc->encrypt($param);
		if (!is_string($param)) {
			// Crypt_XXTEA rejected the key (too long or empty), so no usable ciphertext exists.
			// Return an empty value: the agent then reports a key mismatch instead of the page crashing.
			return '';
		}
		return base64_encode($param);
	}

	private function encrypt_params()
	{
		$params_array = array();
		$args = func_get_args();

		foreach ((array)$args as $arg)
		{
			array_push($params_array,$this->encryptParam($arg));
		}
		return $params_array;
	}

	private function lifecycle_payload_json($payload)
	{
		if (is_array($payload)) {
			return json_encode($payload, JSON_UNESCAPED_SLASHES);
		}
		return (string)$payload;
	}

	/// Start and restart must send the game's configured port. Returns an error
	/// result array when the port is empty, not a number, or 0; returns null when it is fine.
	private function missing_game_port_result($server_port)
	{
		if (is_numeric($server_port) && (int)$server_port > 0 && (int)$server_port <= 65535) {
			return null;
		}
		return array(
			'success' => 0,
			'status' => 'invalid_port',
			'message' => 'No game port is configured for this server, so it was not sent to the agent.',
		);
	}

	private function normalize_lifecycle_result($response, $operation)
	{
		if ($response === NULL) {
			return array('success' => 0, 'status' => 'agent_unreachable', 'message' => 'Agent did not return a lifecycle response.', 'raw_response' => $response);
		}
		if (is_array($response) && xmlrpc_is_fault($response)) {
			return array('success' => 0, 'status' => 'xmlrpc_fault', 'message' => 'Agent returned an XML-RPC fault.', 'raw_response' => $response);
		}
		if (is_array($response)) {
			if (!isset($response['success'])) {
				$response['success'] = !empty($response['verified']) || (isset($response['status']) && in_array((string)$response['status'], array('success', 'stopped', 'started', 'restarted'), true)) ? 1 : 0;
			}
			if (empty($response['message'])) {
				$response['message'] = !empty($response['success']) ? 'Lifecycle operation completed.' : 'Lifecycle operation failed.';
			}
			return $response;
		}
		if (!is_numeric($response)) {
			return array(
				'success' => 0,
				'status' => 'invalid_agent_response',
				'message' => 'Agent returned an incompatible lifecycle response: ' . (string)$response,
				'raw_response' => $response,
			);
		}
		if ($operation === 'start') {
			$messages = array(
				1 => 'Start request accepted.',
				-10 => 'Management home was not found on the agent.',
				-12 => 'Agent could not enter the executable run directory.',
				-13 => 'The server executable does not have execution permission.',
				-14 => 'Start preflight failed; the agent refused to launch while existing runtime evidence survived.',
				-15 => 'Start preflight failed; the agent refused to launch while existing runtime evidence survived.',
			);
			return array(
				'success' => ((int)$response === 1) ? 1 : 0,
				'status' => ((int)$response === 1) ? 'started' : 'start_failed',
				'message' => isset($messages[(int)$response]) ? $messages[(int)$response] : 'Start failed with agent code ' . $response . '.',
				'raw_response' => $response,
			);
		}
		if ($operation === 'restart') {
			$messages = array(
				1 => 'Restart request accepted.',
				-1 => 'Restart stop phase completed but the new Start failed.',
				-2 => 'Restart stop phase failed verification.',
			);
			return array(
				'success' => ((int)$response === 1) ? 1 : 0,
				'status' => ((int)$response === 1) ? 'restarted' : 'restart_failed',
				'message' => isset($messages[(int)$response]) ? $messages[(int)$response] : 'Restart failed with agent code ' . $response . '.',
				'raw_response' => $response,
			);
		}
		return array(
			'success' => ((int)$response === 0) ? 1 : 0,
			'status' => ((int)$response === 0) ? 'stopped' : 'stop_failed',
			'message' => ((int)$response === 0) ? 'Server stopped.' : 'Stop failed or did not verify on the agent.',
			'raw_response' => $response,
		);
	}

	/// \return FALSE If there was problems in the decoding.
	private function decryptParam($param)
	{
		$param_tmp = base64_decode($param_tmp,true);
		$param_tmp = $this->enc->decrypt($param);

		// Lets check in strict mode, so that errors are found.
		$param_tmp = base64_decode($param_tmp,true);

		if ( $param_tmp === FALSE )
			return FALSE;

		$param = $param_tmp;
		return TRUE;
	}

	private function add_enc_chk(&$args)
	{
		$param = "Encryption checking OK";
		if(is_array($args))
		{
			array_push($args, $this->encryptParam($param));
		}
		elseif(is_null($args))
		{
			$args = $this->encryptParam($param);
		}
		else
		{
			$args = array($args, $this->encryptParam($param));
		}
	}

	/// \returns 1 If file exists
	/// \returns 0 If file does not exist
	/// \returns -1 If server not available.
	public function rfile_exists($file)
	{
		$args = $this->encryptParam(trim($file));
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("rfile_exists", $args);
		$status = $this->sendRequest($request);
		if ( $status === 0 )
			return 1;
		if ( empty($status) )
			return -1;
		// File does not exist.
		return 0;
	}

	/// \returns 1 If online
	/// \returns 0 If offline
	/// \returns -1 If encryption key mismatch
	public function status_chk()
	{
		$param = "hello";
		$args = $this->encryptParam($param);
		$request = xmlrpc_encode_request("quick_chk", $args);
		$status = $this->sendRequest($request);
		// If 1 is returned then the encryption key did not match.
		if ( $status === 1 )
			return -1;
		// When 0 is returned everythin is OK.
		else if ( $status === 0 )
			return 1;
		// We could not connect to the remote host, offline?.
		else
			return 0;
	}

	/// \returns 0 When server offline / could not be connected.
	/// \returns the log in $data in case the log can be found.
	public function get_log($screen_type,$home_id,$home_path,&$data,$nb_of_lines = 100, $console_log = false)
	{
		$params_array = $this->encrypt_params($screen_type,$home_id,$home_path,$nb_of_lines,$console_log);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request('get_log',$params_array);
		$response = $this->sendRequest($request);
		return $this->parse_log_reply($response, $data);
	}

	// Turns the agent reply into the get_log return value and fills $data.
	// Returns an error string (not a number) when the agent faulted or the home was not found.
	protected function parse_log_reply($response, &$data)
	{
		if ( $response === NULL )
		{
			if ( $this->last_fault_text !== '' )
				return $this->last_fault_text;
			return 0;
		}

		if ( $response == -10 )
			return 'Agent Returned: -10. Home not found.';
		if ( !is_string($response) )
			$response = (string)(is_scalar($response) ? $response : '');
		@list($retval,$data_tmp) = @explode(";",$response);
		if ($retval == -8 && !empty($data_tmp))
		{
			$data = base64_decode($data_tmp);
		}

		// We get log only with positive values.
		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line)."\n";
			}
		}

		return $retval;
	}

	/// \brief Stops remote server.
	/// \return 1 On success.
	/// \return 0 When server offline / could not be connected.
	/// \return -1 When error occurred
	public function remote_stop_server_result($home_id, $server_ip,
		$server_port, $control_protocol, $control_password, $control_type, $home_path = "", $lifecycle_payload = null)
	{
		$backend = gse_execution_backend($home_id);
		if ($backend === GSE_BACKEND_DOCKER) {
			return $this->docker_stop_result($home_id, $server_ip, $server_port);
		}
		if ($backend === GSE_BACKEND_ERROR) {
			return $this->backend_unreadable_result($home_id);
		}
		$params_array = $this->encrypt_params($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type,$home_path);
		if ($lifecycle_payload !== null) {
			$params_array[] = $this->encryptParam($this->lifecycle_payload_json($lifecycle_payload));
		}
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("stop_server", $params_array);

		$status = $this->sendRequest($request);
		return $this->normalize_lifecycle_result($status, 'stop');
	}

	public function remote_stop_server($home_id, $server_ip,
		$server_port, $control_protocol, $control_password, $control_type, $home_path = "", $lifecycle_payload = null)
	{
		$result = $this->remote_stop_server_result($home_id, $server_ip,
			$server_port, $control_protocol, $control_password, $control_type, $home_path, $lifecycle_payload);

		// Error occurred on the remote end.
		if( empty($result['success']) && isset($result['raw_response']) && (int)$result['raw_response'] === 1 )
			return -1;
		// Server successfully stopped.
		else if ( !empty($result['success']) )
			return 1;
		// Connection problems.
		else
			return 0;
	}

	/// \brief Send a RCON command.
	/// \return 1 On success.

	public function remote_send_rcon_command($home_id, $server_ip,
		$server_port, $control_protocol, $control_password, $control_type, $rconCommand,&$data)
	{
		if (gse_execution_backend($home_id) === GSE_BACKEND_DOCKER) {
			list($request, $error) = gse_container_request($home_id, $server_ip, $server_port);
			if ($request === null) {
				return -1;
			}
			$result = $this->container_game_command_result($home_id, $request, (string)$rconCommand);
			if (!empty($result['success'])) {
				$data .= "Sent to the server console: " . $rconCommand . "\n";
				return 1;
			}
			$code = isset($result['error']['code']) ? $result['error']['code'] : '';
			return ($code === 'agent_unreachable') ? 0 : -1;
		}
		$params_array = $this->encrypt_params($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type, $rconCommand);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("send_rcon_command", $params_array);

		$response = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$response);

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);

			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
			return 1;
		}
		elseif ( $retval === 0 )
			return 0;
		elseif ( $retval === -10 )
			return -10;
		else
			return -1;
	}


	/// \return 1 If success
	/// \return 0 If file does not exist.
	/// \return -1 In case of connection error
	/// \return -2 If failed to read file.
	public function remote_readfile($args,&$data)
	{
		$args = trim($args);
		$args = $this->encryptParam($args);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("readfile", $args);
		$response = $this->sendRequest($request);

		if ( $response === NULL )
			return -1;

		if ( is_array($response) && xmlrpc_is_fault($response))
			return -1;

		@list($retval,$data_tmp) = @explode(";",$response);
		$retval = (integer) $retval;

		if ( $retval === 0 )
			return 0;
		else if ( $retval === -1 )
			return -2;

		$data = base64_decode($data_tmp);
		return 1;
	}

	/// \return 1 If success
	/// \return 0 On failure
	/// \return -1 If agent could not be connected.
	public function remote_writefile($writefile, $content)
	{
		$content = base64_encode($content);
		$params = $this->encrypt_params($writefile,$content);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("writefile", $params);
		$response = $this->sendRequest($request);

		if ( $response === 1 )
			return 1;
		else if ( $response === 0 )
			return 0;
		else
			return -1;
	}

	/// \return 1 If success
	public function remote_rebootnow()
	{
		// Must have a parameter even if one is not used.
		$args = $this->encryptParam("reboot");
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("rebootnow", $args);
		$response = $this->sendRequest($request);

		if ( $response )
			return 1;
	}

	/// Updates the mod located in the game home with steamCmd.
	/// \return 1 If update started successfully
	/// \return 0 If error
	/// \return -1 In case of connection error.
	public function steam_cmd($home_id,$game_home,$mod,$modname,$betaname,$betapwd,$user,$pass,$guard,$exec_folder_path,$exec_path,$precmd,$postcmd,$cfg_os,$lockFiles,$archBits,$gameKey = "",$mode = "")
	{
		$params = $this->encrypt_params($home_id,$game_home,$mod,$modname,$betaname,$betapwd,$user,$pass,$guard,$exec_folder_path,$exec_path,$precmd,$postcmd,$cfg_os,$lockFiles,$archBits,$gameKey,$mode);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("steam_cmd", $params);
		$response = $this->sendRequest($request);

		if ( $response === 1 )
			return 1;
		else if ( $response === 0 )
			return 0;
		else
			return -1;
	}

	/// Starts the native rsync installation (agent contract "install_contract" 1, same on Linux and Windows).
	/// Arguments are sent in the order of the contract. The start reply is only an acceptance, never a
	/// completed install: read installation_status() for the result. Returns one of
	///   'accepted'       the agent answered 1
	///   'rejected'       the agent answered 0 (bad arguments, or a job is already running for the home)
	///   'start_failed'   the agent answered -1 (the worker could not be started)
	///   'bad_key'        the agent refused the encryption key
	///   'agent_fault'    XML-RPC fault (an agent without this method answers like this)
	///   'no_reply'       no answer at all
	///   'unexpected_reply' anything else, which is never treated as success
	public function start_rsync_install_v2($home_id, $management_home, $game_key, $rsync_source, $exec_folder_path, $exec_path, $precmd, $postcmd, $files_to_lock_unlock, $protected_files, $install_mode)
	{
		$params = $this->encrypt_params($home_id, $management_home, $game_key, $rsync_source, $exec_folder_path, $exec_path, $precmd, $postcmd, $files_to_lock_unlock, $protected_files, $install_mode);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("start_rsync_install_v2", $params);
		$response = $this->sendRequest($request);
		if ($response === NULL) {
			return $this->last_fault_text !== '' ? 'agent_fault' : 'no_reply';
		}
		if ($response === 1) {
			return 'accepted';
		}
		if ($response === 0) {
			return 'rejected';
		}
		if ($response === -1) {
			return 'start_failed';
		}
		return $response === 'Bad Encryption Key' ? 'bad_key' : 'unexpected_reply';
	}

	/// The state of one installation, or of the latest one of the home when $installation_id is empty.
	/// Returns the decoded agent reply: success (bool), status ('ok', 'not_found', ...), message and, for 'ok',
	/// the fields of the contract (state, phase, progress_percent, error_code, log_tail, ...).
	/// A fault or a missing answer comes back as success false with status 'agent_unreachable'.
	public function installation_status($home_id, $installation_id = '')
	{
		return $this->installation_rpc("installation_status", $home_id, $installation_id);
	}

	/// Asks the agent to stop one installation. The reply status is cancelled, cancelling, already_finished or
	/// not_found (success is true only for cancelled and cancelling). Game server processes are never touched.
	public function installation_cancel($home_id, $installation_id = '')
	{
		return $this->installation_rpc("installation_cancel", $home_id, $installation_id);
	}

	private function installation_rpc($method, $home_id, $installation_id)
	{
		$params = $this->encrypt_params($home_id, $installation_id);
		$this->add_enc_chk($params);
		$response = $this->sendRequest(xmlrpc_encode_request($method, $params));
		if ($response === NULL) {
			$text = $this->last_fault_text !== '' ? $this->last_fault_text : 'No response from agent.';
			return array('success' => false, 'status' => 'agent_unreachable', 'message' => $text);
		}
		return $this->decode_component_response($response);
	}

	/// Whether the agent can run start_rsync_install_v2: agent_version must answer with rsync_install_v2 and
	/// install_contract both 1. Anything else (old agent, fault, no answer) is "not supported". The caller must
	/// report that and must not fall back to another installer.
	/// Returns array('supported' => bool, 'error_code' => string, 'message' => string).
	public function rsync_install_capability()
	{
		$version = $this->agent_version();
		if (empty($version['success'])) {
			return array('supported' => false, 'error_code' => 'agent_version_unavailable',
				'message' => 'The agent version could not be read, so rsync installation support is unknown.');
		}
		foreach (array('rsync_install_v2', 'install_contract') as $flag) {
			if ((string)($version[$flag] ?? '') !== '1') {
				return array('supported' => false, 'error_code' => 'agent_lacks_rsync_install',
					'message' => 'This agent is too old for rsync installation. Update the agent first.');
			}
		}
		return array('supported' => true, 'error_code' => '', 'message' => '');
	}

	// Returns the latest buildid for $appId
	public function fetch_steam_version($appId, $pureOutput = 0)
	{
		$params = $this->encrypt_params($appId, $pureOutput);
		$this->add_enc_chk($params);

		$request = xmlrpc_encode_request("fetch_steam_version", $params);
		$response = $this->sendRequest($request);

		return $response;
	}

	// Returns -10 if the steamapps/appmanifest file doesn't exist.
	// Returns the version installed otherwise.
	public function installed_steam_version($game_home, $mod, $pureOutput = 0)
	{
		$params = $this->encrypt_params($game_home, $mod, $pureOutput);
		$this->add_enc_chk($params);

		$request = xmlrpc_encode_request("installed_steam_version", $params);
		$response = $this->sendRequest($request);

		return $response;
	}

	// If server is running, stops it. Starts an update. And if the server was running, starts the server upon finishing the update.
	// Returns -10 if an update is currently in place.
	// Returns -9 if the server failed to stop.
	// Returns -8 if the update failed to start.
	// Returns -7 if the server failed to start.
	// Returns 1 on success. (updated, started)
	// Returns 2 if the update was successful, but the server wasn't originally running. So wasn't started.

	// Requires agent timeout to be set to a high value - otherwise return value will be null.
	public function automatic_steam_update(
						$home_id, $home_path, $server_ip, $server_port, $exec_path, $exec_folder_path,
						$control_protocol, $control_password, $control_type,
						$appId, $modname, $betaname, $betapwd, $user, $pass, $guard, $precmd, $postcmd, $cfg_os, $filesToLockUnlock,
						$startup_cmd, $cpu, $nice, $preStart, $envVars, $game_key, $archBits, $console_log = ""
	)
	{
		$params = $this->encrypt_params($home_id, $home_path, $server_ip, $server_port, $exec_path, $exec_folder_path,
						$control_protocol, $control_password, $control_type,
						$appId, $modname, $betaname, $betapwd, $user, $pass, $guard, $precmd, $postcmd, $cfg_os, $filesToLockUnlock,
						$startup_cmd, $cpu, $nice, $preStart, $envVars, $game_key, $archBits, $console_log);

		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("automatic_steam_update", $params);
		$response = $this->sendRequest($request);

		return $response;
	}

	/// Updates the mod located in the game home with master server.
	/// \return 1 If update started successfully
	/// \return 0 If error
	/// \return -1 In case of connection error.
	public function masterServerUpdate($home_id,$home_path,$ms_home_id,$ms_home_path,$exec_folder_path,$exec_path,$precmd,$postcmd)
	{
		$params = $this->encrypt_params($home_id,$home_path,$ms_home_id,$ms_home_path,$exec_folder_path,$exec_path,$precmd,$postcmd);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("master_server_update", $params);
		$response = $this->sendRequest($request);

		if ( $response === 1 )
			return 1;
		else if ( $response === 0 )
			return 0;
		else
			return -1;
	}

	/// \return -1 If could not connect to the remote host.
	/// \return -3 In case of unknown error
	/// \todo This function is not complete. Also the agent side requires work.
	public function start_file_download($url, $dest, $filename, $action = "", $post_script = "" )
	{
		$params_array = $this->encrypt_params($url,$dest,$filename,$action,$post_script);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("start_file_download",$params_array);
		$response = $this->sendRequest($request);

		if( !$response )
			return -1;

		if (is_array($response) && xmlrpc_is_fault($response))
			return -3;

		return $response;
	}

	public function is_file_download_in_progress($pid)
	{
		$args = $this->encryptParam($pid);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("is_file_download_in_progress", $args);
		return $this->sendRequest($request);
	}

	/// Returns the size in KB of a file or folder on the agent (used for download progress bars).
	public function rsync_progress($path)
	{
		$args = $this->encryptParam($path);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("rsync_progress", $args);
		return $this->sendRequest($request);
	}

	public function uncompress_file($file_location, $destination)
	{
		$params_array = $this->encrypt_params($file_location,$destination);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("uncompress_file",$params_array);
		return $this->sendRequest($request);
	}

	/// \return -1 If could not connect to the remote host.
	/// \return -3 In case of unknown error
	/// \todo This function is not complete. Also the agent side requires work.
	/// \return array of files in directory, when request success.
	/// \return -1 If unable to connect to the remote server.
	/// \return -2 In case directory was not accessible.
	/// \return -3 Any other error.
	public function remote_dirlist($args)
	{
		$args = $this->encryptParam($args);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("dirlist",$args);
		if( !$response = $this->sendRequest($request))
			return -1;
		if (is_array($response) && xmlrpc_is_fault($response))
			return -3;
		if( $response < 0 )
			return -2;

		return explode(";", $response);
	}

	/// \return array of files and file info (size owner etc) in directory, when request success.
	/// \return -1 If unable to connect to the remote server.
	/// \return -2 In case directory was not accessible.
	/// \return -3 Any other error.
	public function remote_dirlistfm($args)
	{
		$args = $this->encryptParam($args);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("dirlistfm", $args);
		$response = $this->sendRequest($request);
		if ( $response === NULL )
			return -1;
		if (is_array($response) && xmlrpc_is_fault($response))
			return -3;
		if( $response < 0 )
			return -2;
		if ( $response == 1 )
			return array();

		array_walk_recursive($response, function (&$item, $key) {
			if ($key == 'filename')$item = base64_decode($item);
		});

		return $response;
	}
	/// \returns the number of CPUs on the server
	/// \returns -1 If the server cannot be reached.
	public function cpu_count()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("cpu_count", $args);
		$status = $this->sendRequest($request);
		if ( empty($status) )
		{
			return -1;
		}
		return $status;
	}

	/// \return 1 If everything ok
	/// \return -1 If connection could not be established.
	/// \return -2 In other errors.
	/// \todo Other return values?
	// Starts game server
	/// Sends one game-container RPC. The agent replies with JSON text in the
	/// gse.container.v1 result shape; this returns it as an array (never NULL).
	private function container_rpc($method, array $params)
	{
		$params_array = array();
		foreach ($params as $param) {
			$params_array[] = $this->encryptParam(is_array($param) ? json_encode($param, JSON_UNESCAPED_SLASHES) : $param);
		}
		$this->add_enc_chk($params_array);
		$response = $this->sendRequest(xmlrpc_encode_request($method, $params_array));
		if ($response === NULL) {
			return array('success' => 0, 'status' => 'agent_unreachable', 'state' => 'unknown', 'message' => 'Agent did not answer the container request.', 'error' => array('code' => 'agent_unreachable'));
		}
		if (is_array($response) && xmlrpc_is_fault($response)) {
			return array('success' => 0, 'status' => 'xmlrpc_fault', 'state' => 'unknown', 'message' => 'The agent does not support container game servers (update the agent).', 'error' => array('code' => 'unsupported_agent'));
		}
		$decoded = is_string($response) ? json_decode($response, true) : (is_array($response) ? $response : null);
		if (!is_array($decoded)) {
			return array('success' => 0, 'status' => 'invalid_agent_response', 'state' => 'unknown', 'message' => 'The agent returned an unreadable container response.', 'error' => array('code' => 'invalid_agent_response'));
		}
		$decoded['success'] = !empty($decoded['success']) ? 1 : 0;
		if (empty($decoded['message']) && isset($decoded['error']['message'])) {
			$decoded['message'] = $decoded['error']['message'];
		}
		$decoded['execution_backend'] = GSE_BACKEND_DOCKER;
		return $decoded;
	}

	public function container_capabilities_result()
	{
		return $this->container_rpc("container_capabilities", array());
	}

	public function container_game_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
		$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log, array $request)
	{
		return $this->container_rpc("container_game_start", array($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
			$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log, $request));
	}

	public function container_game_stop_result($home_id, array $request)
	{
		return $this->container_rpc("container_game_stop", array($home_id, $request));
	}

	public function container_game_status_result($home_id, array $request)
	{
		return $this->container_rpc("container_game_status", array($home_id, $request));
	}

	public function container_game_command_result($home_id, array $request, $line)
	{
		return $this->container_rpc("container_game_command", array($home_id, $request, $line));
	}

	public function container_game_logs_result($home_id, array $request, $lines = 200)
	{
		return $this->container_rpc("container_game_logs", array($home_id, $request, (int)$lines));
	}

	public function container_game_remove_result($home_id, array $request)
	{
		return $this->container_rpc("container_game_remove", array($home_id, $request));
	}

	/// Docker-backed start: same arguments as universal_start_result. Never falls back to native.
	private function docker_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
		$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log)
	{
		list($request, $error) = gse_container_request($home_id, $server_ip, $server_port);
		if ($request === null) {
			return gse_execution_refusal('start_failed', $error);
		}
		$result = $this->container_game_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
			$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log, $request);
		gse_execution_record_state($home_id, $result);
		if (!empty($result['success'])) {
			$result['status'] = 'started';
			$result['message'] = 'Container start accepted; waiting for the game to come online.';
		} else {
			$result['status'] = 'start_failed';
			$result['message'] = 'Container start failed: ' . (isset($result['message']) ? $result['message'] : 'unknown error');
		}
		return $result;
	}

	/// Docker-backed stop: console stop command, bounded wait, then docker stop.
	private function docker_stop_result($home_id, $server_ip, $server_port, $force = false)
	{
		list($request, $error) = gse_container_request($home_id, $server_ip, $server_port);
		if ($request === null) {
			return gse_execution_refusal('stop_failed', $error);
		}
		if ($force) {
			$request['stop_command'] = '';
		}
		$result = $this->container_game_stop_result($home_id, $request);
		gse_execution_record_state($home_id, $result);
		$result['status'] = !empty($result['success']) ? 'stopped' : 'stop_failed';
		if (!empty($result['success'])) {
			$result['message'] = 'Server stopped.';
		}
		return $result;
	}

	/// Refusal when the backend of a home cannot be read: do nothing rather than guess.
	private function backend_unreadable_result($home_id)
	{
		return gse_execution_refusal('backend_unknown', 'The execution backend for this server could not be read; no action was taken.', array('execution_backend' => GSE_BACKEND_ERROR));
	}

	public function universal_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
		$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log = "", $lifecycle_payload = null)
	{
		$port_error = $this->missing_game_port_result($server_port);
		if ($port_error !== null) {
			return $port_error;
		}
		$backend = gse_execution_backend($home_id);
		if ($backend === GSE_BACKEND_DOCKER) {
			return $this->docker_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
				$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log);
		}
		if ($backend === GSE_BACKEND_ERROR) {
			return $this->backend_unreadable_result($home_id);
		}
		$params_array = $this->encrypt_params($home_id, $game_home, $game_binary,
			$run_dir, $startup_cmd, $server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log);
		if ($lifecycle_payload !== null) {
			$params_array[] = $this->encryptParam($this->lifecycle_payload_json($lifecycle_payload));
		}
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("universal_start", $params_array);
		$response = $this->sendRequest($request);
		return $this->normalize_lifecycle_result($response, 'start');
	}

	public function universal_start($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
		$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log = "", $lifecycle_payload = null)
	{
		$result = $this->universal_start_result($home_id, $game_home, $game_binary, $run_dir, $startup_cmd,
			$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log, $lifecycle_payload);
		if (!empty($result['success'])) {
			return 1;
		}
		return isset($result['raw_response']) ? $result['raw_response'] : -1;
	}

	/// The files the agent must lock for a home: only the files listed in the game XML <lock_files> tag.
	/// Executables and libraries are not locked on their own: a locked program can fail to start on Windows,
	/// and the XML decides which files a game needs locked.
	public function lock_files_text($server_xml)
	{
		if(isset($server_xml->lock_files) && !empty($server_xml->lock_files)){
			return trim((string)$server_xml->lock_files);
		}
		return "";
	}

	public function lock_additional_home_files($game_home, $filesToLockUnlock, $action)
	{
		$params_array = $this->encrypt_params($game_home, $filesToLockUnlock, $action);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("lock_additional_files", $params_array);
		$response = $this->sendRequest($request);
		if($response === NULL)
			return -1;

		if (is_array($response) && xmlrpc_is_fault($response))
			return -2;

		return $response;
	}

	/// Read-only health report for one home from the agent (contract 1, see docs/features/assistant-diagnose-home.md).
	/// Agents 1.14.0+: diagnose_home(home_id, check). The agent finds the home folder itself from the id.
	/// \returns the report array (it has 'error' when the agent does not know the home).
	/// \returns NULL when the agent is unreachable, does not know the method (too old), has another key, or faults.
	public function diagnose_home($home_id)
	{
		$params_array = $this->encrypt_params($home_id);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("diagnose_home", $params_array);
		$response = $this->sendRequest($request);
		if (!is_array($response) || xmlrpc_is_fault($response)) {
			return NULL;
		}
		return $response;
	}

	/// \returns the os of the remote host.
	public function what_os()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("what_os", $args);
		$status = $this->sendRequest($request);
		return "$status";
	}

	/// \return Available IP addresses of the remote host.
	/// \return empty array if no ip's are found.
	/// \return array containing the ip's on success.
	public function discover_ips()
	{
		$args = "chk";
		$args = $this->encryptParam($args);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("discover_ips", $args);
		$status = $this->sendRequest($request);

		if ( $status == 0 )
			return array();

		return explode(",",$status);
	}

	/// \brief Checks if the server is running.
	/// \return 1 If is
	/// \return 0 If is not
	/// \return -1 If agent could not be reached.
		public function is_screen_running($screen_type,$home_id)
		{
			if ($screen_type === SCREEN_TYPE_HOME && gse_execution_backend($home_id) === GSE_BACKEND_DOCKER) {
				list($request, $error) = gse_container_request($home_id, '0.0.0.0', 1);
				if ($request === null) {
					return -1;
				}
				$result = $this->container_game_status_result($home_id, $request);
				$state = isset($result['result']['game_state']) ? $result['result']['game_state'] : 'UNKNOWN';
				if (in_array($state, array('ONLINE', 'STARTING'), true)) {
					return 1;
				}
				return in_array($state, array('STOPPED', 'CREATED', 'FAILED', 'OOM'), true) ? 0 : -1;
			}
		$params = $this->encrypt_params($screen_type,$home_id);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("is_screen_running", $params);
		$status = $this->sendRequest($request);
		if ( $status === 1 )
			return 1;
		else if ( $status === 0 )
			return 0;
		else
				return -1;
		}

		public function remote_server_status($home_id, $server_ip, $server_port, $query_port = "", $rcon_port = "", $startup_timeout = 180, $state_hint = "")
		{
			if (gse_execution_backend($home_id) === GSE_BACKEND_DOCKER) {
				list($request, $error) = gse_container_request($home_id, $server_ip, $server_port);
				$result = $request === null
					? array('success' => 0, 'message' => $error, 'result' => array('game_state' => 'UNKNOWN'))
					: $this->container_game_status_result($home_id, $request + array('include_stats' => 1));
				if ($request !== null) {
					gse_execution_record_state($home_id, $result);
				}
				return gse_container_status_to_agent_status($result, $server_ip, $server_port, $query_port, $rcon_port);
			}
			$params = $this->encrypt_params($home_id, $server_ip, $server_port, $query_port, $rcon_port, $startup_timeout, $state_hint);
			$this->add_enc_chk($params);
			$request = xmlrpc_encode_request("server_status", $params);
			$status = $this->sendRequest($request);

			if (is_array($status) && !xmlrpc_is_fault($status)) {
				return $status;
			}

			return array(
				'status' => 'UNKNOWN',
				'ready' => 0,
				'process_running' => 0,
				'session_running' => 0,
				'game_port_listening' => 0,
				'query_port_listening' => 0,
				'rcon_port_listening' => 0,
				'pid' => '',
				'session_name' => '',
				'ip' => $server_ip,
				'port' => $server_port,
				'query_port' => $query_port,
				'rcon_port' => $rcon_port,
				'last_error' => 'Agent status RPC unavailable.',
				'query_info' => ''
			);
		}

		public function status_sample()
	{
		$args = $this->encrypt_params("status_sample");
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("status_sample", $args);
		$reply = $this->sendRequest($request);
		// A fault (old agent, changed key) comes back as text so the poller can mark UNKNOWN, not DOWN.
		if ($reply === NULL && $this->last_fault_text !== '') {
			return "FAULT:" . $this->last_fault_text;
		}
		return $reply;
	}

		public function mon_stats()
	{
		$args = $this->encrypt_params("mon_stats");
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("mon_stats", $args);
		$response = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$response);

		$data = NULL;

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
		}

		return $data;
	}

	/// \brief copies a game home on the filesystem.
	/// \return 1 On success.
	/// \return 0 When server offline / could not be connected.
	/// \return -1 When error occurred
	/// Usually a -1 happens because of a connection timeout during the copy.  This is expected
	public function clone_home($source_home, $dest_home, $owner)
	{
		$params_array = $this->encrypt_params($source_home, $dest_home, $owner);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("clone_home", $params_array);
		$status = $this->sendRequest($request);

		// Copy was successful.
		if( $status === 1 )
			return 1;
		// Copy failed.
		else if ( $status === 0 )
			return 0;
		// Connection problems.
		else
			return -1;
	}


	/// \brief removes a game home from the filesystem.
	/// \return 1 On success.
	/// \return 0 When server offline / could not be connected.
	/// \return -1 When error occurred
	public function remove_home($game_home_del)
	{
		$args = $this->encryptParam($game_home_del);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("remove_home", $args);
		$status = $this->sendRequest($request);

		// Delete was successful.
		if( $status === 1 )
			return 1;
		// Delete failed.
		else if ( $status === 0 )
			return 0;
		// Connection problems.
		else
			return -1;
	}

	public function remote_restart_server_result($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type,
			$home_path,$server_exe,$run_dir,$cmd,$cpu,$nice,$preStart, $envVars, $game_key, $console_log = "", $restart_reason = "", $lifecycle_payload = null)
	{
		$port_error = $this->missing_game_port_result($server_port);
		if ($port_error !== null) {
			return $port_error;
		}
		$backend = gse_execution_backend($home_id);
		if ($backend === GSE_BACKEND_DOCKER) {
			$stop = $this->docker_stop_result($home_id, $server_ip, $server_port);
			if (empty($stop['success'])) {
				$stop['status'] = 'restart_failed';
				$stop['raw_response'] = -2;
				return $stop;
			}
			$start = $this->docker_start_result($home_id, $home_path, $server_exe, $run_dir, $cmd,
				$server_port, $server_ip, $cpu, $nice, $preStart, $envVars, $game_key, $console_log);
			$start['status'] = !empty($start['success']) ? 'restarted' : 'restart_failed';
			$start['raw_response'] = !empty($start['success']) ? 1 : -1;
			return $start;
		}
		if ($backend === GSE_BACKEND_ERROR) {
			return $this->backend_unreadable_result($home_id);
		}
		$params_array = $this->encrypt_params($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type,
			$home_path,$server_exe,$run_dir,$cmd,$cpu,$nice,$preStart,$envVars, $game_key, $console_log, $restart_reason);
		if ($lifecycle_payload !== null) {
			$params_array[] = $this->encryptParam($this->lifecycle_payload_json($lifecycle_payload));
		}
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("restart_server", $params_array);

		$status = $this->sendRequest($request);
		return $this->normalize_lifecycle_result($status, 'restart');
	}

	public function remote_restart_server($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type,
			$home_path,$server_exe,$run_dir,$cmd,$cpu,$nice,$preStart, $envVars, $game_key, $console_log = "", $restart_reason = "", $lifecycle_payload = null)
	{
		$result = $this->remote_restart_server_result($home_id,$server_ip,$server_port,
			$control_protocol,$control_password,$control_type,
			$home_path,$server_exe,$run_dir,$cmd,$cpu,$nice,$preStart, $envVars, $game_key, $console_log, $restart_reason, $lifecycle_payload);
		$status = isset($result['raw_response']) ? $result['raw_response'] : null;

		if (!empty($result['success'])) {
			return 1;
		}

		//  Error server cant stop.
		if( $status === -2 )
			return -2;
		// Error server cant start.
		else if ( $status === -1 )
			return -1;
		//// OK successfully restarted.
		else if ( $status === 1 )
			return 1;
		// Connection problems.
		else
			return 0;
	}

	public function remote_force_stop_server($home_id, $server_ip, $server_port, $home_path, $lifecycle_payload = null)
	{
		$backend = gse_execution_backend($home_id);
		if ($backend === GSE_BACKEND_DOCKER) {
			return $this->docker_stop_result($home_id, $server_ip, $server_port, true);
		}
		if ($backend === GSE_BACKEND_ERROR) {
			return $this->backend_unreadable_result($home_id);
		}
		$params_array = $this->encrypt_params($home_id, $server_ip, $server_port, $home_path);
		if ($lifecycle_payload !== null) {
			$params_array[] = $this->encryptParam($this->lifecycle_payload_json($lifecycle_payload));
		}
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("force_stop_server", $params_array);
		$response = $this->sendRequest($request);
		return $this->normalize_lifecycle_result($response, 'stop');
	}

	public function sudo_exec($command)
	{
		$args = $this->encryptParam($command);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("sudo_exec", $args);

		$status = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$status);

		$data = NULL;

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line)."\n";
			}
			return $data;
		}
		return 0;
	}

	/// Starts a restic job on the agent. Returns 'started' on success, or the agent's
	/// error word. Returns FALSE if the agent did not answer.
	public function restic_job_start($job_id, $argv_json, $env_json)
	{
		$args = $this->encrypt_params($job_id, $argv_json, $env_json);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("restic_job_start", $args);
		$values = $this->decode_restic_job_reply($this->sendRequest($request));
		if ($values === FALSE || !isset($values[0]))
			return FALSE;
		return $values[0];
	}

	/// Reads a restic job. Returns array(state, exit, output), or FALSE if the agent did not answer.
	/// state is running, done, lost or missing.
	public function restic_job_status($job_id)
	{
		$args = $this->encryptParam($job_id);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("restic_job_status", $args);
		$values = $this->decode_restic_job_reply($this->sendRequest($request));
		if ($values === FALSE || !isset($values[0]))
			return FALSE;
		return array(
			'state' => $values[0],
			'exit' => isset($values[1]) ? $values[1] : '',
			'output' => isset($values[2]) ? $values[2] : '',
		);
	}

	/// Game switch folder step on the agent (space, park, unpark, discard, status).
	/// Returns array('ok', ...) or array('error', reason), or FALSE if the agent did not answer
	/// or does not know the call yet (older agent).
	public function home_switch_slot($action, $home_id)
	{
		$args = $this->encrypt_params((string)$action, (string)(int)$home_id);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("home_switch_slot", $args);
		$values = $this->decode_restic_job_reply($this->sendRequest($request));
		if ($values === FALSE || !isset($values[0]) || ($values[0] !== 'ok' && $values[0] !== 'error'))
			return FALSE;
		while (count($values) > 1 && end($values) === '')
			array_pop($values);
		return $values;
	}

	/// The agent replies "1;" then one base64 line per value. Returns the decoded values, or FALSE.
	private function decode_restic_job_reply($response)
	{
		@list($retval, $data_tmp) = @explode(";", (string)$response, 2);
		if ($retval != 1 || $data_tmp === NULL)
			return FALSE;
		$values = array();
		foreach (explode('\n', $data_tmp) as $line)
			$values[] = base64_decode(trim($line));
		return $values;
	}

	public function exec($command)
	{
		$args = $this->encryptParam($command);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("exec", $args);
		$response = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$response);

		$data = NULL;

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
		}
		return $data;
	}

	public function secure_path($action, $path)
	{
		$params_array = $this->encrypt_params($action, $path);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("secure_path", $params_array);

		$status = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$status);

		$data = NULL;

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
		}
		return $data;
	}

	public function get_chattr($path)
	{
		$args = $this->encryptParam($path);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("get_chattr", $args);
		$status = $this->sendRequest($request);

		@list($retval,$data_tmp) = @explode(";",$status);

		$data = NULL;

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
		}
		return $data;
	}

	// Windows agents run Pure-FTPd under Cygwin, which needs /cygdrive/c/GSE/... paths, but the panel stores
	// Windows paths (C:\GSE\...). Linux paths come back unchanged. Used for FTP home directories.
	public static function ftp_agent_path($path)
	{
		$path = trim((string)$path);
		if ($path === '')
			return $path;
		if (preg_match('#^([A-Za-z]):[\\/]*(.*)$#', $path, $match))
			$path = '/cygdrive/' . strtolower($match[1]) . '/' . $match[2];
		$path = str_replace('\\', '/', $path);
		$path = preg_replace('#/+#', '/', $path);
		return ($path === '/') ? $path : rtrim($path, '/');
	}

	// The reason the agent gave for the last ftp_mgr() call that returned 0.
	public $ftp_error = '';

	public function ftp_mgr($action, $login = "", $password = "", $home_path = "")
	{
		if ($action === "useradd" or $action === "usermod")
			$home_path = self::ftp_agent_path($home_path);
		$this->ftp_error = '';
		$params_array = $this->encrypt_params($action, $login, $password, $home_path);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("ftp_mgr", $params_array);
		$status = $this->sendRequest($request);

		// The Windows agent answers with the plain Pure-FTPd text ("ERROR: ..." when it failed).
		// The Linux agent answers "1;<base64 lines>". Accept both forms.
		if (is_string($status) and !preg_match('/^\s*-?\d+(;|\s*$)/', $status))
		{
			if (preg_match('/^\s*(ERROR:|Bad Encryption Key)/', $status))
			{
				$this->ftp_error = trim(preg_replace('/^\s*ERROR:\s*/', '', $status));
				return 0;
			}
			return $status;
		}

		@list($retval,$data_tmp) = @explode(";",$status);

		$data = '';

		if ( $retval > 0 )
		{
			$data_tmp = is_string($data_tmp) ? $data_tmp : '';
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$decoded_line = base64_decode($line);
				if(!preg_match("/^[\s|\t]*$/", $decoded_line))
					$data .= "$decoded_line\n";
			}
			return $data;
		}
		return 0;
	}

	// Does this FTP login exist on the agent? Asks for the one account. The agent's full account list
	// does not work on Windows agents, so it is only used as a fallback.
	public function ftp_login_exists($login)
	{
		$details = $this->ftp_mgr("show", $login);
		if (is_string($details) and preg_match('/^\s*Login\s*:/mi', $details))
			return TRUE;

		$list = $this->ftp_mgr("list");
		if (is_string($list))
		{
			foreach (explode("\n", $list) as $line)
			{
				$parts = preg_split('/\s+/', trim($line));
				if (isset($parts[0]) and $parts[0] === (string)$login)
					return TRUE;
			}
		}
		return FALSE;
	}

	public function compress_files($files,$destination,$archive_name,$archive_type)
	{
		$params_array = $this->encrypt_params($files,$destination,$archive_name,$archive_type);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("compress_files",$params_array);
		return $this->sendRequest($request);
	}

	public function stop_fastdl()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("stop_fastdl",$args);
		return $this->sendRequest($request);
	}

	public function restart_fastdl()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("restart_fastdl",$args);
		return $this->sendRequest($request);
	}

	public function fastdl_status()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("fastdl_status",$args);
		$response = $this->sendRequest($request);
		if($response === -1 or $response === 0)
			return -1;
		return 1;
	}

	public function fastdl_get_aliases()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("fastdl_get_aliases",$args);
		$response = $this->sendRequest($request);
		if(!is_array($response) or count((array)$response) == 0)
			return -1;
		return $response;
	}

	public function fastdl_add_alias($alias,$home,$match_file_extension,$match_client_ip)
	{
		$params_array = $this->encrypt_params($alias,$home,$match_file_extension,$match_client_ip);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("fastdl_add_alias",$params_array);
		return $this->sendRequest($request);
	}

	public function fastdl_del_alias($aliases)
	{
		if(is_array($aliases))
		{
			$params_array = array();
			foreach ((array)$aliases as $alias)
			{
				$params_array[] = $this->encryptParam($alias);
			}
		}
		else
			$params_array = array(0 => $this->encryptParam($aliases));

		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("fastdl_del_alias",$params_array);
		return $this->sendRequest($request);
	}

	public function fastdl_get_info()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("fastdl_get_info",$args);
		$response = $this->sendRequest($request);
		if($response === -1 or $response == 0)
			return -1;
		return $response;
	}

	public function fastdl_create_config($fd_address, $fd_port, $listing, $autostart_on_agent_startup)
	{
		$params_array = $this->encrypt_params($fd_address, $fd_port, $listing, $autostart_on_agent_startup);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("fastdl_create_config",$params_array);
		return $this->sendRequest($request);
	}

	/// Pushes a home's fastdl files to the file server. $target is "user@host:/path/" or empty.
	public function fastdl_sync($home_id, $game_type, $target, $excludes)
	{
		$params_array = $this->encrypt_params($home_id, $game_type, $target, $excludes);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("fastdl_sync", $params_array);
		return $this->sendRequest($request);
	}

	public function agent_restart()
	{
		$args = $this->encryptParam('restart');
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_restart", $args);
		$response = $this->sendRequest($request);
		if($response === -1)
			return -1;
		return 1;
	}

	public function component_update($payload)
	{
		$args = $this->encryptParam($payload);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("component_update", $args);
		$response = $this->sendRequest($request);
		if (is_array($response) && xmlrpc_is_fault($response)) {
			return array('success' => false, 'status' => 'xmlrpc_fault', 'message' => isset($response['faultString']) ? $response['faultString'] : 'XML-RPC fault');
		}
		if (is_array($response)) {
			$data = array();
			foreach ((array)$response as $key => $value) {
				$data[$key] = is_string($value) ? base64_decode($value) : $value;
			}
			if (isset($data['success'])) {
				$data['success'] = in_array((string)$data['success'], array('1', 'true', 'yes'), true);
			}
			return $data;
		}
		if ($response === NULL) {
			return array('success' => false, 'status' => 'agent_unreachable', 'message' => 'No response from agent.');
		}
		return array('success' => false, 'status' => 'unexpected_response', 'message' => (string)$response);
	}

	public function agent_self_update($payload)
	{
		$args = $this->encryptParam($payload);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_self_update", $args);
		return $this->decode_component_response($this->sendRequest($request));
	}

	public function agent_version()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_version", $args);
		return $this->decode_component_response($this->sendRequest($request));
	}

	public function agent_update_status()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_update_status", $args);
		return $this->decode_component_response($this->sendRequest($request));
	}

	public function agent_resource_snapshot()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_resource_snapshot", $args);
		return $this->decode_component_response($this->sendRequest($request));
	}

	/// Hardware inventory (GSE Resource Intelligence). An agent that predates this call answers with an XML-RPC
	/// fault. That is "unsupported", not an error, so postRequest is used here (sendRequest would log every fault
	/// and turn it into "agent unreachable"). The fault comes back as status 'xmlrpc_fault'.
	public function agent_hardware_inventory()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("agent_hardware_inventory", $args);
		return $this->decode_component_response($this->postRequest($request));
	}

	/// Capability probe for the diagnostics contract (docs/agent-diagnostics-protocol.md).
	/// Returns array('state' => 'offline'|'unsupported'|'ok', 'caps' => array|null).
	/// An agent that is online but has no diag_capabilities method answers with an XML-RPC fault.
	/// That is "unsupported", not an error, so the fault is not written to the log here.
	public function diag_probe()
	{
		if ($this->status_chk() !== 1) {
			return array('state' => 'offline', 'caps' => null);
		}
		$args = NULL;
		$this->add_enc_chk($args);
		$reply = $this->postRequest(xmlrpc_encode_request("diag_capabilities", $args));
		if (!is_array($reply) || remote_reply_is_fault($reply)) {
			return array('state' => 'unsupported', 'caps' => null);
		}
		$caps = diag_parse_capabilities($this->decode_component_response($reply));
		return array('state' => $caps === null ? 'unsupported' : 'ok', 'caps' => $caps);
	}

	/// Runs one diagnostic tool on the agent. $params is an array, sent as JSON.
	/// Always returns the array from diag_parse_run_reply().
	public function diag_run($tool, $params)
	{
		$params_array = $this->encrypt_params($tool, json_encode($params));
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("diag_run", $params_array);
		$response = $this->sendRequest($request);
		if ($response === NULL) {
			$text = $this->last_fault_text !== '' ? $this->last_fault_text : 'No response from agent.';
			return array('success' => false, 'status' => 'agent_unreachable', 'message' => $text,
				'result' => array(), 'duration_ms' => 0, 'truncated' => false);
		}
		return diag_parse_run_reply($this->decode_component_response($response));
	}

	private function decode_component_response($response)
	{
		if (is_array($response) && xmlrpc_is_fault($response)) {
			return array('success' => false, 'status' => 'xmlrpc_fault', 'message' => isset($response['faultString']) ? $response['faultString'] : 'XML-RPC fault');
		}
		if (is_array($response)) {
			$data = array();
			foreach ((array)$response as $key => $value) {
				$data[$key] = is_string($value) ? base64_decode($value) : $value;
			}
			if (isset($data['success'])) {
				$data['success'] = in_array((string)$data['success'], array('1', 'true', 'yes'), true);
			}
			return $data;
		}
		if ($response === NULL) {
			return array('success' => false, 'status' => 'agent_unreachable', 'message' => 'No response from agent.');
		}
		return array('success' => false, 'status' => 'unexpected_response', 'message' => (string)$response);
	}

	public function scheduler_list_tasks()
	{
		$args = NULL;
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("scheduler_list_tasks", $args);
		$response = $this->sendRequest($request);
		if($response === -1 or $response == 0)
			return -1;
		else
		{
			$data = array();
			foreach ((array)$response as $id => $task)
			{
				$task = trim(base64_decode($task));
				$data[$id] = $task;
			}
			ksort($data);
			return $data;
		}
	}

	public function scheduler_del_task($id)
	{
		$args = $this->encryptParam($id);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("scheduler_del_task",$args);
		return $this->sendRequest($request);
	}

	public function scheduler_add_task($job)
	{
		$args = $this->encryptParam($job);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("scheduler_add_task",$args);
		return $this->sendRequest($request);
	}

	public function scheduler_edit_task($job_id, $job)
	{
		$params_array = $this->encrypt_params($job_id, $job);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("scheduler_edit_task",$params_array);
		return $this->sendRequest($request);
	}

	public function remote_get_file_part($file, $offset, &$data)
	{
		$params_array = $this->encrypt_params($file, $offset);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("get_file_part",$params_array);
		$response = $this->sendRequest($request);

		if ( $response === NULL )
			return -1;

		if ( is_array($response) && xmlrpc_is_fault($response))
			return -1;

		if ( $response === -1 )
			return -1;

		list($cur_offset,$data_tmp) = explode(";",$response);
		$data = base64_decode($data_tmp);
		return $cur_offset;
	}

	public function shell_action($action, $arguments)
	{
		$params_array = $this->encrypt_params($action, $arguments);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("shell_action", $params_array);
		$response = $this->sendRequest($request);

		if (is_array($response) && xmlrpc_is_fault($response))
			return NULL;

		$data = NULL;

		if (is_array($response) and !empty($response))
		{
			$data = array();
			foreach ((array)$response as $key => $value)
			{
				$data[$key] = base64_decode($value);
			}
			return $data;
		}

		@list($retval,$data_tmp) = @explode(";",$response);

		if ( $retval > 0 )
		{
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$data .= base64_decode($line);
			}
		}
		return $data;
	}

	public function stop_update($home_id)
	{
		$args = $this->encryptParam($home_id);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("stop_update", $args);
		$response = $this->sendRequest($request);

		if ($response === NULL)
			return -1;

		if (is_array($response) && xmlrpc_is_fault($response))
			return -1;

		if ($response === 1)
			return -1;

		return 1;
	}

	public function send_steam_guard_code($home_id, $sgc)
	{
		$params_array = $this->encrypt_params($home_id, $sgc);
		$this->add_enc_chk($params_array);
		$request = xmlrpc_encode_request("send_steam_guard_code", $params_array);
		$response = $this->sendRequest($request);

		if ($response === NULL)
			return -1;

		if (is_array($response) && xmlrpc_is_fault($response))
			return -1;

		if ($response === 1)
			return -1;

		return 1;
	}

		/// Updates the mod located in the game home with steamCmd.
	/// \return 1 If update started successfully
	/// \return 0 If error
	/// \return -1 In case of connection error.
	public function steam_workshop($home_id, $mods_full_path,
								   $workshop_id, $mods_list,
								   $regex, $mods_backreference_index,
								   $variable, $place_after, $mod_string,
								   $string_separator, $config_file_path,
								   $post_install, $mod_names_list,
								   $anonymous_login, $user, $pass,
								   $download_method, $url_list, $filename_list)
	{
		$params = $this->encrypt_params($home_id, $mods_full_path,
										$workshop_id, $mods_list,
										$regex, $mods_backreference_index,
										$variable, $place_after, $mod_string,
										$string_separator, $config_file_path,
										$post_install, $mod_names_list,
										$anonymous_login, $user, $pass,
										$download_method, $url_list, $filename_list);
		$this->add_enc_chk($params);
		$request = xmlrpc_encode_request("steam_workshop", $params);
		$response = $this->sendRequest($request);

		// Connection Error
		if ($response === NULL)
			return -3;
		// Subroutine Failure
		if(is_array($response) && xmlrpc_is_fault($response))
			return -2;
		// Error unmet condition
		if ($response === -1)
			return -1;
		//OK
		if($response === 1)
			return 1;
		//Unknown response
		return -4;
	}

	public function get_workshop_mods_info(&$data, $home_id = "")
	{
		$args = $this->encryptParam($home_id === "" ? "mods_info" : $home_id);
		$this->add_enc_chk($args);
		$request = xmlrpc_encode_request("get_workshop_mods_info", $args);
		$response = $this->sendRequest($request);
		$data = array();
		// Offline
		if ($response === NULL)
			return -3;
		// Failure
		if(is_array($response) && xmlrpc_is_fault($response))
			return -2;
		// mods directory does not exists
		if($response === -1)
			return -1;

		if(preg_match("/^1;/", $response))
		{
			list($retval, $data_tmp) = explode(";", $response);
			$lines = explode('\n',$data_tmp);
			foreach ((array)$lines as $line)
			{
				$decoded_line = base64_decode($line);
				$fields = explode("\t", $decoded_line);
				if(count($fields) >= 8)
				{
					$mod_string = $fields[0];
					if($mod_string != "")
					{
						$data["$mod_string"] = array(
							'mod_string' => $fields[0],
							'workshop_mod_id' => $fields[1],
							'title' => $fields[2],
							'installed_folder' => $fields[3],
							'installed_path' => $fields[4],
							'workshop_app_id' => $fields[5],
							'install_status' => $fields[6],
							'install_time' => $fields[7],
							'last_update_time' => isset($fields[8]) ? $fields[8] : $fields[7],
						);
					}
				}
				else
				{
					@list($string_name, $mod_title) = explode(':', $decoded_line, 2);
					if($string_name != "" and $mod_title != "")
						$data["$string_name"] = $mod_title;
				}
			}
			return $retval;
		}
		//Unknown response
		return -4;
	}
}
?>
