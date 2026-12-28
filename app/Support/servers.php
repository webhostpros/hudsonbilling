<?php
declare(strict_types=1);

function hudson_external_servers(): array
{
    $sql = "SELECT s.*,
      CASE WHEN s.server_type='hudsonpanel' THEN (SELECT COUNT(*) FROM hosting_accounts h WHERE h.external_server_id=s.id)
           ELSE (SELECT COUNT(*) FROM vps_services v WHERE v.external_server_id=s.id) END AS local_account_count
      FROM external_servers s ORDER BY s.server_type,s.priority,s.id";
    return hudson_database()->query($sql)->fetchAll();
}

function hudson_external_server(int $id, bool $withSecrets = false): ?array
{
    $q = hudson_database()->prepare('SELECT * FROM external_servers WHERE id=? LIMIT 1');
    $q->execute([$id]);
    $server = $q->fetch();
    if (!$server) return null;
    if ($withSecrets) {
        $server['api_key'] = !empty($server['encrypted_api_key']) ? hudson_domain_secret_decrypt((string) $server['encrypted_api_key']) : '';
        $server['api_secret'] = !empty($server['encrypted_api_secret']) ? hudson_domain_secret_decrypt((string) $server['encrypted_api_secret']) : '';
    }
    return $server;
}

function hudson_external_server_url(string $value, string $label): string
{
    $url = rtrim(trim($value), '/');
    if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') throw new InvalidArgumentException($label . ' must be a valid HTTPS URL.');
    return $url;
}

function hudson_external_server_save(array $input): int
{
    $id = (int) ($input['id'] ?? 0);
    $type = (string) ($input['server_type'] ?? 'hudsonpanel');
    if (!in_array($type, ['hudsonpanel','virtualizor'], true)) throw new InvalidArgumentException('Choose HudsonPanel or Virtualizor.');
    $name = trim((string) ($input['name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Enter a server name of 120 characters or fewer.');
    $apiUrl = hudson_external_server_url((string) ($input['api_url'] ?? ''), 'API URL');
    $panelInput = trim((string) ($input['panel_url'] ?? ''));
    $panelUrl = $panelInput === '' ? $apiUrl : hudson_external_server_url($panelInput, 'Panel URL');
    $priority = filter_var($input['priority'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>9999]]);
    if ($priority === false) throw new InvalidArgumentException('Priority must be between 1 and 9999. Lower numbers provision first.');
    $db = hudson_database();
    $existing = $id ? hudson_external_server($id) : null;
    if ($id && !$existing) throw new RuntimeException('That server was not found.');
    if ($existing && $type !== (string) $existing['server_type']) throw new InvalidArgumentException('A saved server type cannot be changed. Add a separate connection instead.');
    $apiKey = trim((string) ($input['api_key'] ?? ''));
    $apiSecret = trim((string) ($input['api_secret'] ?? ''));
    $encryptedKey = $apiKey !== '' ? hudson_domain_secret_encrypt($apiKey) : ($existing['encrypted_api_key'] ?? null);
    $encryptedSecret = $apiSecret !== '' ? hudson_domain_secret_encrypt($apiSecret) : ($existing['encrypted_api_secret'] ?? null);
    if (!$encryptedKey) throw new InvalidArgumentException('Enter the server API key.');
    if ($type === 'virtualizor' && !$encryptedSecret) throw new InvalidArgumentException('Enter the Virtualizor API password.');
    if ($id) {
        $connectionChanged = $apiUrl !== (string) $existing['api_url'] || $apiKey !== '' || $apiSecret !== '';
        $connectionStatus = $connectionChanged ? 'untested' : (string) $existing['connection_status'];
        $remoteCount = $connectionChanged ? null : $existing['remote_account_count'];
        $lastChecked = $connectionChanged ? null : $existing['last_checked_at'];
        $lastError = $connectionChanged ? null : $existing['last_error'];
        $q = $db->prepare('UPDATE external_servers SET server_type=?,name=?,api_url=?,panel_url=?,encrypted_api_key=?,encrypted_api_secret=?,priority=?,active=?,connection_status=?,remote_account_count=?,last_checked_at=?,last_error=? WHERE id=?');
        $q->execute([$type,$name,$apiUrl,$panelUrl,$encryptedKey,$encryptedSecret,(int)$priority,isset($input['active'])?1:0,$connectionStatus,$remoteCount,$lastChecked,$lastError,$id]);
    } else {
        $q = $db->prepare('INSERT INTO external_servers(server_type,name,api_url,panel_url,encrypted_api_key,encrypted_api_secret,priority,active) VALUES(?,?,?,?,?,?,?,?)');
        $q->execute([$type,$name,$apiUrl,$panelUrl,$encryptedKey,$encryptedSecret,(int)$priority,isset($input['active'])?1:0]);
        $id = (int) $db->lastInsertId();
    }
    return $id;
}

function hudson_external_server_json_request(string $url, array $headers, string $provider): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false]);
    $body = curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);$error=curl_error($handle);curl_close($handle);
    if ($body === false) throw new RuntimeException('Connection failed: ' . $error);
    $data = json_decode($body,true);
    if ($status < 200 || $status >= 300) throw new RuntimeException($provider . ' returned HTTP ' . $status . ' for the read-only request.');
    if (!is_array($data)) throw new RuntimeException($provider . ' returned a non-JSON response for the read-only request.');
    return $data;
}

function hudson_virtualizor_api_request(array $server,string $action,array $post=[],array $query=[]): array
{
    if (($server['server_type']??'') !== 'virtualizor' || empty($server['api_key']) || empty($server['api_secret'])) throw new RuntimeException('A connected Virtualizor master is required.');
    $baseUrl=rtrim((string)$server['api_url'],'/');
    $endpoint=str_ends_with(strtolower((string)parse_url($baseUrl,PHP_URL_PATH)),'/index.php')?$baseUrl:$baseUrl.'/index.php';
    $url=$endpoint.'?'.http_build_query(['act'=>$action,'api'=>'json','adminapikey'=>$server['api_key'],'adminapipass'=>$server['api_secret']]+$query);
    $handle=curl_init($url);$options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>180,CURLOPT_FOLLOWLOCATION=>false];
    if($post){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=http_build_query($post);}
    curl_setopt_array($handle,$options);$body=curl_exec($handle);$status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);$error=curl_error($handle);curl_close($handle);
    if($body===false)throw new RuntimeException('Virtualizor connection failed: '.$error);
    $data=json_decode($body,true);
    if($status<200||$status>=300)throw new RuntimeException('Virtualizor returned HTTP '.$status.'.');
    if(!is_array($data))throw new RuntimeException('Virtualizor returned a non-JSON response.');
    if(!empty($data['error']))throw new RuntimeException('Virtualizor rejected the request. Review the plan, template, IP pool, and node capacity.');
    return$data;
}

function hudson_virtualizor_set_suspended(array $server,string $vpsId,bool $suspended): void
{
    try {
        $reply=hudson_virtualizor_api_request($server,'vs',[],[$suspended?'suspend':'unsuspend'=>$vpsId]);
        if(!empty($reply['done']))return;
    } catch (Throwable $exception) {}
    // Nothing is wrong when the VPS is already the way we want it.
    $list=hudson_virtualizor_api_request($server,'vs',['vpsid'=>$vpsId]);
    foreach((array)($list['vs']??[])as$row)if((string)($row['vpsid']??'')===$vpsId&&isset($row['suspended'])&&(bool)(int)$row['suspended']===$suspended)return;
    throw new RuntimeException('Virtualizor did not confirm that the VPS was '.($suspended?'suspended':'turned back on').'.');
}

function hudson_external_server_request(array $server): array
{
    $type = (string) $server['server_type'];
    if ($type === 'hudsonpanel') {
        $baseUrl = rtrim((string) $server['api_url'], '/');
        $headers = ['Authorization: Bearer ' . $server['api_key'], 'Accept: application/json'];
        return hudson_external_server_json_request($baseUrl . '/api/v1/hosting-platform/accounts/count',$headers,'HudsonPanel');
    }
    return hudson_virtualizor_api_request($server,'vs');
}

function hudson_external_server_count(array $server, array $data): int
{
    foreach (['total','count','total_count'] as $key) if (isset($data[$key]) && is_numeric($data[$key])) return max(0,(int)$data[$key]);
    foreach ($server['server_type'] === 'hudsonpanel' ? ['accounts','data','items'] : ['vs','vps','data'] as $key) if (isset($data[$key]) && is_array($data[$key])) return count($data[$key]);
    return array_is_list($data) ? count($data) : 0;
}

function hudson_external_server_test(int $id): int
{
    $server = hudson_external_server($id,true);
    if (!$server) throw new RuntimeException('That server was not found.');
    try {
        $count = hudson_external_server_count($server,hudson_external_server_request($server));
        hudson_database()->prepare("UPDATE external_servers SET connection_status='connected',remote_account_count=?,last_checked_at=NOW(),last_error=NULL WHERE id=?")->execute([$count,$id]);
        return $count;
    } catch (Throwable $e) {
        hudson_database()->prepare("UPDATE external_servers SET connection_status='error',last_checked_at=NOW(),last_error=? WHERE id=?")->execute([substr($e->getMessage(),0,500),$id]);
        throw $e;
    }
}

function hudson_external_server_for_provisioning(string $type): ?array
{
    $q = hudson_database()->prepare("SELECT id FROM external_servers WHERE server_type=? AND active=1 AND connection_status='connected' ORDER BY priority,id LIMIT 1");
    $q->execute([$type]);$id=(int)$q->fetchColumn();
    return $id ? hudson_external_server($id,true) : null;
}
