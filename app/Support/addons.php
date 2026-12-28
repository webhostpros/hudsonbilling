<?php
declare(strict_types=1);

function hudson_service_addons(): array
{
    $addons = hudson_database()->query('SELECT * FROM service_addons ORDER BY sort_order, name')->fetchAll();
    $links = hudson_database()->query('SELECT addon_id, service_plan_id FROM service_addon_plans')->fetchAll();
    $byAddon = [];
    foreach ($links as $link) $byAddon[(int) $link['addon_id']][] = (int) $link['service_plan_id'];
    foreach ($addons as &$addon) $addon['plan_ids'] = $byAddon[(int) $addon['id']] ?? [];
    unset($addon);
    return $addons;
}

function hudson_addon_billing_months(array $addon,int $serviceMonths): int
{
    hudson_billing_price_column($serviceMonths);
    return ($addon['billing_mode']??'recurring')==='one_time'?1:$serviceMonths;
}
function hudson_addon_price_column(array $addon,int $serviceMonths): string
{
    return hudson_billing_require_available_term($addon,hudson_addon_billing_months($addon,$serviceMonths));
}
function hudson_addon_attach_order(int $orderId,int $serviceOrderId,array $addon,int $months,?float $renewalPrice=null): void
{
    $mode=($addon['billing_mode']??'recurring')==='one_time'?'one_time':'recurring';
    hudson_database()->prepare('INSERT INTO service_order_addons(order_id,service_order_id,addon_id,billing_term_months,billing_mode,renewal_price)VALUES(?,?,?,?,?,?)')->execute([$orderId,$serviceOrderId,(int)$addon['id'],hudson_addon_billing_months($addon,$months),$mode,$mode==='recurring'?$renewalPrice:null]);
}

function hudson_addon_slug(string $name): string
{
    $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-'));
    return substr($slug !== '' ? $slug : 'addon-' . bin2hex(random_bytes(3)), 0, 80);
}

function hudson_addon_prices(array $input): array
{
    $prices = [];
    foreach (['monthly_price','annual_price','two_year_price','three_year_price','four_year_price','five_year_price'] as $key) {
        $value = filter_var($input[$key] ?? 0, FILTER_VALIDATE_FLOAT);
        if ($value === false || $value < 0 || $value > 100000) throw new InvalidArgumentException('Addon prices must be between 0 and 100,000.');
        $prices[$key] = round((float) $value, 2);
    }
    return $prices;
}

function hudson_addon_term_flags(array $input): array
{
    $flags=[];
    foreach (['monthly','annual','two_year','three_year','four_year','five_year'] as $term) $flags[$term.'_enabled']=isset($input['term_enabled'][$term.'_price'])?1:0;
    if (!array_sum($flags)) throw new InvalidArgumentException('Enable at least one addon billing term.');
    return $flags;
}

function hudson_addon_save(array $input): int
{
    $database = hudson_database();
    $id = (int) ($input['id'] ?? 0);
    $name = trim((string) ($input['name'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    if ($name === '' || $description === '') throw new InvalidArgumentException('Add an addon name and description.');
    $prices = hudson_addon_prices($input);
    $mode=$input['billing_mode']??null;
    if($mode===null&&$id>0){$q=$database->prepare('SELECT billing_mode FROM service_addons WHERE id=?');$q->execute([$id]);$mode=$q->fetchColumn()?:'recurring';}
    $mode=(string)($mode??'recurring');
    if(!in_array($mode,['recurring','one_time'],true))throw new InvalidArgumentException('Choose recurring or one-time billing.');
    $flags=hudson_addon_term_flags($mode==='one_time'?['term_enabled'=>['monthly_price'=>1]]:$input);
    if($mode==='one_time'){foreach($prices as$key=>$value){$prices[$key]=$prices['monthly_price'];$flags[str_replace('_price','_enabled',$key)]=$key==='monthly_price'?1:0;}}

    $active = isset($input['active']) ? 1 : 0;
    $planIds = hudson_admin_client_ids((array) ($input['plan_ids'] ?? []));
    $database->beginTransaction();
    try {
        if ($id > 0) {
            $query = $database->prepare('UPDATE service_addons SET name=?, description=?, monthly_price=?, monthly_enabled=?, annual_price=?, annual_enabled=?, two_year_price=?, two_year_enabled=?, three_year_price=?, three_year_enabled=?, four_year_price=?, four_year_enabled=?, five_year_price=?, five_year_enabled=?, active=?,billing_mode=? WHERE id=?');
            $values=[];foreach($prices as$key=>$price){$values[]=$price;$values[]=$flags[str_replace('_price','_enabled',$key)];}
            $query->execute([$name,$description,...$values,$active,$mode,$id]);
            if (!$query->rowCount() && !(bool) $database->query('SELECT id FROM service_addons WHERE id=' . $id)->fetchColumn()) throw new RuntimeException('That addon was not found.');
        } else {
            $slug = hudson_addon_slug($name);
            $taken = $database->prepare('SELECT 1 FROM service_addons WHERE slug=?');
            $taken->execute([$slug]);
            if ($taken->fetchColumn()) $slug = substr($slug, 0, 72) . '-' . bin2hex(random_bytes(3));
            $query = $database->prepare('INSERT INTO service_addons(slug,name,description,monthly_price,monthly_enabled,annual_price,annual_enabled,two_year_price,two_year_enabled,three_year_price,three_year_enabled,four_year_price,four_year_enabled,five_year_price,five_year_enabled,active,billing_mode,sort_order) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,(SELECT COALESCE(MAX(a.sort_order),0)+10 FROM service_addons a))');
            $values=[];foreach($prices as$key=>$price){$values[]=$price;$values[]=$flags[str_replace('_price','_enabled',$key)];}
            $query->execute([$slug,$name,$description,...$values,$active,$mode]);
            $id = (int) $database->lastInsertId();
        }
        $database->prepare('DELETE FROM service_addon_plans WHERE addon_id=?')->execute([$id]);
        if ($planIds) {
            $valid = $database->prepare("SELECT id FROM service_plans WHERE active=1 AND id IN (" . implode(',', array_fill(0, count($planIds), '?')) . ')');
            $valid->execute($planIds);
            $insert = $database->prepare('INSERT INTO service_addon_plans(addon_id,service_plan_id) VALUES(?,?)');
            foreach ($valid->fetchAll(PDO::FETCH_COLUMN) as $planId) $insert->execute([$id,(int)$planId]);
        }
        $database->commit();
        return $id;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
}

function hudson_addon_delete(int $id): void
{
    $query = hudson_database()->prepare('DELETE FROM service_addons WHERE id=?');
    $query->execute([$id]);
    if (!$query->rowCount()) throw new RuntimeException('That addon was not found.');
}
