<?php
declare(strict_types=1);

function hudson_admin_client_ids(array $input): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $input), static fn (int $id): bool => $id > 0)));
    return array_slice($ids, 0, 200);
}

function hudson_admin_find_clients(string $search,int $limit=12): array
{
    $search=trim($search);if(hudson_text_length($search)<2)return[];$limit=max(1,min(20,$limit));$needle='%'.addcslashes(ltrim($search,"# \t\n\r\0\x0B"),'%_\\').'%';$db=hudson_database();
    $sql="SELECT u.id,u.customer_number,u.first_name,u.last_name,u.email,u.status,
      (SELECT GROUP_CONCAT(DISTINCT d.domain_name ORDER BY d.domain_name SEPARATOR ', ') FROM domains d WHERE d.user_id=u.id) AS account_domains,
      (SELECT GROUP_CONCAT(DISTINCT h.primary_domain ORDER BY h.primary_domain SEPARATOR ', ') FROM hosting_accounts h WHERE h.user_id=u.id AND h.primary_domain IS NOT NULL AND h.primary_domain<>'') AS hosting_domains,
      (SELECT GROUP_CONCAT(DISTINCT linked.domain_name ORDER BY linked.domain_name SEPARATOR ', ') FROM hosting_accounts h2 INNER JOIN domain_hosting_links l ON l.hosting_account_id=h2.id INNER JOIN domains linked ON linked.id=l.domain_id WHERE h2.user_id=u.id) AS linked_domains
      FROM users u WHERE u.role='customer' AND (
        CONCAT_WS(' ',u.first_name,u.last_name) LIKE ? ESCAPE '\\\\' OR u.first_name LIKE ? ESCAPE '\\\\' OR u.last_name LIKE ? ESCAPE '\\\\' OR u.email LIKE ? ESCAPE '\\\\' OR CAST(u.customer_number AS CHAR) LIKE ? ESCAPE '\\\\'
        OR EXISTS(SELECT 1 FROM domains d WHERE d.user_id=u.id AND d.domain_name LIKE ? ESCAPE '\\\\')
        OR EXISTS(SELECT 1 FROM hosting_accounts h WHERE h.user_id=u.id AND h.primary_domain LIKE ? ESCAPE '\\\\')
        OR EXISTS(SELECT 1 FROM hosting_accounts h3 INNER JOIN domain_hosting_links l3 ON l3.hosting_account_id=h3.id INNER JOIN domains d3 ON d3.id=l3.domain_id WHERE h3.user_id=u.id AND d3.domain_name LIKE ? ESCAPE '\\\\')
      ) ORDER BY (LOWER(u.email)=LOWER(?)) DESC,(CAST(u.customer_number AS CHAR)=?) DESC,u.first_name,u.last_name LIMIT ".$limit;
    $q=$db->prepare($sql);$q->execute([$needle,$needle,$needle,$needle,$needle,$needle,$needle,$needle,$search,ltrim($search,'#')]);$rows=$q->fetchAll();foreach($rows as&$row){$domains=[];foreach(['account_domains','hosting_domains','linked_domains']as$key)foreach(explode(',',(string)($row[$key]??''))as$domain){$domain=trim($domain);if($domain!=='')$domains[$domain]=true;}$row['domains']=array_slice(array_keys($domains),0,6);unset($row['account_domains'],$row['hosting_domains'],$row['linked_domains']);}unset($row);return$rows;
}

function hudson_admin_client_delete_preview(array $ids): array
{
    $ids = hudson_admin_client_ids($ids);
    if (!$ids) return [];
    $database = hudson_database();
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $query = $database->prepare("SELECT id, first_name, last_name, email, company, status, created_at FROM users WHERE role = 'customer' AND id IN ($placeholders) ORDER BY created_at DESC");
    $query->execute($ids);
    $clients = $query->fetchAll();

    foreach ($clients as &$client) {
        $userId = (int) $client['id'];
        $plans = $database->prepare('SELECT DISTINCT sp.name FROM service_orders so INNER JOIN service_plans sp ON sp.id = so.service_plan_id WHERE so.user_id = ? ORDER BY sp.name');
        $plans->execute([$userId]);
        $names = array_map('strval', $plans->fetchAll(PDO::FETCH_COLUMN));
        $client['plans'] = $names ?: ['No plan'];
        $client['blocked'] = [];

        $checks = [
            ["SELECT COUNT(*) FROM hosting_accounts WHERE user_id = ? AND provider_account_id IS NOT NULL AND provider_account_id <> ''", 'connected hosting'],
            ["SELECT COUNT(*) FROM domains WHERE user_id = ? AND ((registrar_domain_id IS NOT NULL AND registrar_domain_id <> '') OR registration_status IN ('pending','active','transferring'))", 'registered or processing domains'],
            ["SELECT COUNT(*) FROM domain_orders WHERE user_id = ? AND status IN ('processing','complete')", 'submitted domain orders'],
            ["SELECT COUNT(*) FROM vps_services WHERE user_id = ? AND virtualizor_vps_id IS NOT NULL AND virtualizor_vps_id <> ''", 'connected VPS services'],
            ['SELECT COUNT(*) FROM payment_transactions WHERE order_id IN (SELECT id FROM orders WHERE user_id = ?)', 'payment records'],
        ];
        foreach ($checks as [$sql, $label]) {
            $check = $database->prepare($sql);
            $check->execute([$userId]);
            if ((int) $check->fetchColumn() > 0) $client['blocked'][] = $label;
        }
    }
    unset($client);
    return $clients;
}

function hudson_admin_delete_clients(array $ids, int $adminId): int
{
    $clients = hudson_admin_client_delete_preview($ids);
    if (!$clients) throw new RuntimeException('No customer accounts were selected.');
    foreach ($clients as $client) {
        if ($client['blocked']) throw new RuntimeException('One or more selected accounts still have protected services or payment records. Remove those accounts from the selection and try again.');
    }

    $database = hudson_database();
    $database->beginTransaction();
    try {
        foreach ($clients as $client) {
            $userId = (int) $client['id'];
            $database->prepare('DELETE FROM domain_service_requests WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM domain_orders WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM domains WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM vps_credential_access_log WHERE actor_user_id = ? OR vps_service_id IN (SELECT id FROM vps_services WHERE user_id = ?)')->execute([$userId, $userId]);
            $database->prepare('DELETE FROM vps_services WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM hosting_accounts WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM service_orders WHERE user_id = ?')->execute([$userId]);
            $database->prepare('DELETE FROM orders WHERE user_id = ?')->execute([$userId]);
            $database->prepare("DELETE FROM users WHERE id = ? AND role = 'customer'")->execute([$userId]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
    error_log('HudsonBilling admin ' . $adminId . ' deleted ' . count($clients) . ' customer account(s).');
    return count($clients);
}
