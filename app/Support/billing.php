<?php
declare(strict_types=1);

function hudson_billing_terms(): array{return[1=>'Monthly',12=>'Yearly',24=>'2 years',36=>'3 years',48=>'4 years',60=>'5 years'];}
function hudson_billing_price_column(int $months): string{return[1=>'monthly_price',12=>'annual_price',24=>'two_year_price',36=>'three_year_price',48=>'four_year_price',60=>'five_year_price'][$months]??throw new InvalidArgumentException('Choose a valid billing term.');}
function hudson_billing_enabled_column(int $months): string{return[1=>'monthly_enabled',12=>'annual_enabled',24=>'two_year_enabled',36=>'three_year_enabled',48=>'four_year_enabled',60=>'five_year_enabled'][$months]??throw new InvalidArgumentException('Choose a valid billing term.');}
function hudson_billing_term_available(array $item,int $months): bool{return !empty($item[hudson_billing_enabled_column($months)]);}
function hudson_billing_available_terms(array $item): array{if(($item['billing_mode']??'recurring')==='one_time')return hudson_billing_term_available($item,1)?[1=>'One time']:[];return array_filter(hudson_billing_terms(),static fn($label,$months)=>hudson_billing_term_available($item,(int)$months),ARRAY_FILTER_USE_BOTH);}
function hudson_billing_term_label(array $item,int $months): string{return($item['billing_mode']??'recurring')==='one_time'?'One-time purchase':(hudson_billing_terms()[$months]??($months.' months'));}
function hudson_billing_require_available_term(array $item,int $months): string{$column=hudson_billing_price_column($months);if(!hudson_billing_term_available($item,$months))throw new RuntimeException('That billing term is not available for this product.');return$column;}
function hudson_service_plans(?string $type=null): array
{
    $sql='SELECT * FROM service_plans WHERE active=1';$params=[];if($type!==null){$sql.=' AND service_type=?';$params[]=$type;}$sql.=' ORDER BY sort_order,name';$q=hudson_database()->prepare($sql);$q->execute($params);return$q->fetchAll();
}
function hudson_service_plan(string $slug): ?array{$q=hudson_database()->prepare('SELECT * FROM service_plans WHERE slug=? AND active=1 LIMIT 1');$q->execute([$slug]);return$q->fetch()?:null;}
/* Customers can always order: without PayPal set up, invoices are paid by arrangement with you. */
function hudson_pay_later_allowed(): bool{return hudson_setting_on('allow_pay_later')||hudson_setting('paypal_client_id')==='';}
/* Plans shown on the front page and in the cart. */
function hudson_catalog_plans(): array{try{return hudson_database()->query('SELECT * FROM service_plans WHERE hidden=0 AND active=1 ORDER BY sort_order,name')->fetchAll();}catch(Throwable $exception){return[];}}
function hudson_billing_profile(int $userId): array{$q=hudson_database()->prepare('SELECT * FROM billing_profiles WHERE user_id=?');$q->execute([$userId]);return$q->fetch()?:[];}
function hudson_billing_profile_validate(array $input): array
{
    $required=['phone','address1','city','state_province','postal_code','country_code'];$out=[];foreach($required as$key){$out[$key]=trim((string)($input[$key]??''));if($out[$key]==='')throw new InvalidArgumentException('Complete every required account and billing field.');}$out['company']=trim((string)($input['company']??''));$out['address2']=trim((string)($input['address2']??''));$out['country_code']=strtoupper($out['country_code']);if(!preg_match('/^[A-Z]{2}$/',$out['country_code']))throw new InvalidArgumentException('Use a two-letter country code.');$out['phone']=hudson_phone_for_storage($out['phone'],$out['country_code'])??$out['phone'];foreach($out as$key=>$value)$out[$key]=substr($value,0,in_array($key,['company','address1','address2'],true)?190:100);return$out;
}
function hudson_billing_profile_save(int $userId,array $input): array
{
    $p=hudson_billing_profile_validate($input);hudson_database()->prepare('INSERT INTO billing_profiles(user_id,company,phone,address1,address2,city,state_province,postal_code,country_code)VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE company=VALUES(company),phone=VALUES(phone),address1=VALUES(address1),address2=VALUES(address2),city=VALUES(city),state_province=VALUES(state_province),postal_code=VALUES(postal_code),country_code=VALUES(country_code)')->execute([$userId,$p['company']?:null,$p['phone'],$p['address1'],$p['address2']?:null,$p['city'],$p['state_province'],$p['postal_code'],$p['country_code']]);return$p;
}
function hudson_service_order_create(int $userId,array $plan,int $months): int
{
    $column=hudson_billing_price_column($months);$price=(float)$plan[$column];$type=(string)$plan['service_type'];$orderId=hudson_order_create($userId,[['product_type'=>$type,'product_reference'=>(string)$plan['slug'],'description'=>$plan['name'].' · '.hudson_billing_terms()[$months],'quantity'=>1,'unit_price'=>$price]],'pending_admin_approval','pay_later');hudson_database()->prepare('INSERT INTO service_orders(order_id,user_id,service_plan_id,billing_term_months)VALUES(?,?,?,?)')->execute([$orderId,$userId,(int)$plan['id'],$months]);return$orderId;
}
function hudson_account_service_orders(int $userId): array
{
    $q=hudson_database()->prepare("SELECT so.*,sp.slug,sp.service_type,sp.name,sp.description,sp.billing_mode,o.status AS order_status FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id WHERE so.user_id=? AND so.status<>'cancelled' AND o.status NOT IN('cancelled','refunded') ORDER BY so.created_at DESC");$q->execute([$userId]);return$q->fetchAll();
}

/* Creates (id 0) or updates a plan from the admin plan form and returns its id. */
function hudson_plan_save(array $input, int $id = 0): int
{
    $db = hudson_database();
    $text = static function (string $key, int $max) use ($input): string {
        $value = trim((string) ($input[$key] ?? ''));
        if ($value === '' || hudson_text_length($value) > $max) throw new InvalidArgumentException('Enter a plan name and description within the displayed limits.');
        return $value;
    };
    $limit = static function (string $key, int $max) use ($input): ?int {
        $value = trim((string) ($input[$key] ?? ''));
        if ($value === '') return null;
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($number === false) throw new InvalidArgumentException('Plan limits must be whole numbers, or left blank.');
        return $number;
    };
    $type = (string) ($input['service_type'] ?? '');
    if (!in_array($type, HUDSON_SERVICE_TYPES, true)) throw new InvalidArgumentException('Choose a valid service type.');
    $mode = (string) ($input['billing_mode'] ?? 'recurring');
    if (!in_array($mode, ['recurring', 'one_time'], true)) throw new InvalidArgumentException('Choose a valid billing mode.');
    $values = [
        'name' => $text('name', 120), 'description' => $text('description', 255), 'service_type' => $type, 'billing_mode' => $mode,
        'website_limit' => $limit('website_limit', 10000), 'storage_gb' => $limit('storage_gb', 100000), 'cpu_cores' => $limit('cpu_cores', 1024),
        'memory_gb' => $limit('memory_gb', 4096), 'bandwidth_gb' => $limit('bandwidth_gb', 1000000),
        'features' => hudson_text_slice(trim((string) ($input['features'] ?? '')), 0, 5000) ?: null,
        'active' => isset($input['active']) ? 1 : 0, 'hidden' => isset($input['hidden']) ? 1 : 0,
    ];
    $anyTerm = false;
    foreach (array_keys(hudson_billing_terms()) as $months) {
        $priceColumn = hudson_billing_price_column($months);
        $price = filter_var($input[$priceColumn] ?? null, FILTER_VALIDATE_FLOAT);
        if ($price === false || $price < 0 || $price > 100000) throw new InvalidArgumentException('Enter a valid price for every billing term.');
        $enabled = $mode === 'one_time' ? $months === 1 : isset($input['term_enabled'][$priceColumn]);
        $values[$priceColumn] = round($price, 2);
        $values[hudson_billing_enabled_column($months)] = $enabled ? 1 : 0;
        $anyTerm = $anyTerm || $enabled;
    }
    if (!$anyTerm) throw new InvalidArgumentException('Turn on at least one billing term.');

    if ($id > 0) {
        $query = $db->prepare('SELECT service_type,(SELECT COUNT(*) FROM service_orders WHERE service_plan_id=service_plans.id) AS orders FROM service_plans WHERE id=?');
        $query->execute([$id]);
        $current = $query->fetch();
        if (!$current) throw new RuntimeException('That plan was not found.');
        if ($current['service_type'] !== $type && (int) $current['orders'] > 0) throw new RuntimeException('This plan already has customer orders, so its service type cannot be changed. Create a new plan for a different service.');
    } else {
        $base = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($values['name'])) ?? '', '-') ?: 'plan', 0, 68);
        $slug = $base;
        $query = $db->prepare('SELECT 1 FROM service_plans WHERE slug=?');
        for ($suffix = 2; $query->execute([$slug]) && $query->fetchColumn(); $suffix++) $slug = $base . '-' . $suffix;
        $values['slug'] = $slug;
        $values['sort_order'] = (int) $db->query('SELECT COALESCE(MAX(sort_order),0)+10 FROM service_plans')->fetchColumn();
    }

    $db->beginTransaction();
    try {
        if ($id > 0) {
            $db->prepare('UPDATE service_plans SET ' . implode(',', array_map(static fn (string $column): string => $column . '=?', array_keys($values))) . ' WHERE id=?')->execute([...array_values($values), $id]);
        } else {
            $db->prepare('INSERT INTO service_plans(' . implode(',', array_keys($values)) . ')VALUES(' . implode(',', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
            $id = (int) $db->lastInsertId();
        }
        // Without a connected server the plan is set up by hand, so an empty choice removes the link.
        if ($type === 'hosting' && (int) ($input['hosting_external_server_id'] ?? 0) > 0) hudson_hosting_plan_mapping_save($id, $input);
        else $db->prepare('DELETE FROM hosting_plan_mappings WHERE service_plan_id=?')->execute([$id]);
        if ($type === 'vps' && (int) ($input['external_server_id'] ?? 0) > 0) hudson_vps_plan_mapping_save(['service_plan_id' => $id] + $input);
        else $db->prepare('DELETE FROM vps_plan_mappings WHERE service_plan_id=?')->execute([$id]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        throw $exception;
    }
    return $id;
}
