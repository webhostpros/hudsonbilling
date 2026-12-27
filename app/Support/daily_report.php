<?php
declare(strict_types=1);

function hudson_report_browser_request(): bool
{
    if (PHP_SAPI === 'cli' || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true)) return false;
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return $agent !== '' && !preg_match('/bot|crawl|spider|slurp|monitor|headless|curl|wget|python|uptime|preview/i', $agent);
}

function hudson_report_customer(): ?array
{
    if (hudson_is_impersonating()) return null;
    return hudson_current_user();
}

function hudson_report_visit(): void
{
    if (!hudson_report_browser_request() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') return;
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (preg_match('#^/(account|cart)(/|$)#', $path)) return;
    try {
        $user = hudson_report_customer();
        if (hudson_is_impersonating() || ($user['role'] ?? '') === 'admin') return;
        // A random session identifier, never the authentication session ID or an IP address.
        $_SESSION['hudson_report_visitor'] ??= bin2hex(random_bytes(32));
        $day = (new DateTimeImmutable('now', new DateTimeZone(hudson_timezone())))->format('Y-m-d');
        $q = hudson_database()->prepare('INSERT INTO report_visits(report_day,visitor_key,page_views) VALUES(?,?,1) ON DUPLICATE KEY UPDATE page_views=page_views+1');
        $q->execute([$day, hash('sha256', $_SESSION['hudson_report_visitor'])]);
    } catch (Throwable $e) { error_log('HudsonBilling daily report: visitor recording unavailable.'); }
}

function hudson_report_cart(array $items, bool $checkout = false, ?int $orderId = null): void
{
    if (!hudson_report_browser_request()) return;
    try {
        $user = hudson_report_customer();
        if (hudson_is_impersonating() || ($user['role'] ?? '') === 'admin') return;
        // Project an allowlist only: cart data can contain VPS passwords and transfer keys.
        $safe = [];
        foreach ($items as $item) {
            $type = (string) ($item['type'] ?? '');
            if (!in_array($type, ['hosting','vps','other','addon','domain_registration','domain_transfer'], true)) continue;
            $slug = (string) ($item['plan_slug'] ?? '');
            $safe[] = ['type'=>$type, 'plan'=>preg_match('/^[a-z0-9-]{1,100}$/D', $slug) ? $slug : ''];
        }
        if (!$safe && empty($_SESSION['hudson_report_cart'])) return;
        $isNew = empty($_SESSION['hudson_report_cart']);
        $_SESSION['hudson_report_cart'] ??= bin2hex(random_bytes(32));
        $firstCheckout = $checkout && empty($_SESSION['hudson_report_checkout_started']);
        $now = gmdate('Y-m-d H:i:s');
        $q = hudson_database()->prepare('INSERT INTO report_carts(cart_key,user_id,items_json,started_at,updated_at,checkout_at,order_id) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE user_id=COALESCE(VALUES(user_id),user_id),items_json=VALUES(items_json),updated_at=VALUES(updated_at),checkout_at=COALESCE(checkout_at,VALUES(checkout_at)),order_id=COALESCE(order_id,VALUES(order_id))');
        $q->execute([hash('sha256', $_SESSION['hudson_report_cart']), $user['id'] ?? null, json_encode($safe, JSON_THROW_ON_ERROR), $now, $now, $checkout ? $now : null, $orderId]);
        $day = (new DateTimeImmutable('now', new DateTimeZone(hudson_timezone())))->format('Y-m-d');
        $q = hudson_database()->prepare('INSERT INTO report_cart_days(report_day,cart_key,is_new,checkout_started) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE is_new=GREATEST(is_new,VALUES(is_new)),checkout_started=GREATEST(checkout_started,VALUES(checkout_started))');
        $q->execute([$day,hash('sha256', $_SESSION['hudson_report_cart']), (int)$isNew, (int)$firstCheckout]);
        if ($checkout) $_SESSION['hudson_report_checkout_started'] = true;
    } catch (Throwable $e) { error_log('HudsonBilling daily report: cart recording unavailable.'); }
}

function hudson_report_day_window(?DateTimeImmutable $now = null): array
{
    $zone = new DateTimeZone(hudson_timezone());
    $end = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone)->setTime(0,0);
    $start = $end->modify('-1 day');
    return ['day'=>$start->format('Y-m-d'), 'start'=>$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'end'=>$end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
}

function hudson_report_daily_activity(): array
{
    $window = hudson_report_day_window();
    try {
        $db = hudson_database();
        $started = $db->query('SELECT started_at FROM report_tracking_state WHERE id=1')->fetchColumn();
        if (!$started) throw new RuntimeException('Tracking not installed');
        $q = $db->prepare('SELECT COUNT(*) visitors,COALESCE(SUM(page_views),0) page_views FROM report_visits WHERE report_day=?');
        $q->execute([$window['day']]); $traffic = $q->fetch();
        $q = $db->prepare('SELECT COUNT(*) active_carts,COALESCE(SUM(d.is_new),0) new_carts,COALESCE(SUM(d.checkout_started),0) checkout_starts,COALESCE(SUM(c.order_id IS NOT NULL),0) submitted_carts,COALESCE(SUM(c.order_id IS NULL AND JSON_LENGTH(c.items_json)>0),0) unfinished_carts,COALESCE(SUM(c.order_id IS NULL AND JSON_LENGTH(c.items_json)>0 AND c.user_id IS NULL),0) anonymous_unfinished FROM report_cart_days d JOIN report_carts c ON c.cart_key=d.cart_key WHERE d.report_day=?');
        $q->execute([$window['day']]); $carts = $q->fetch();
        // Select only customer-owned, unfinished carts and still-unpaid submitted orders.
        // Current state is checked at report time, so later completed carts are excluded.
        $q = $db->prepare("SELECT c.user_id,u.email,u.email_verified_at,c.items_json,c.updated_at,c.order_id,o.order_number,o.status FROM report_cart_days d JOIN report_carts c ON c.cart_key=d.cart_key JOIN users u ON u.id=c.user_id LEFT JOIN orders o ON o.id=c.order_id AND o.user_id=c.user_id WHERE d.report_day=? AND u.role='customer' AND u.status IN('active','pending') AND ((c.order_id IS NULL AND JSON_LENGTH(c.items_json)>0) OR (o.removed_at IS NULL AND o.status IN('draft','pending_payment','pending_admin_approval') AND o.total>0)) ORDER BY c.updated_at DESC LIMIT 51");
        $q->execute([$window['day']]); $leads = $q->fetchAll();
        $more = count($leads)>50; $leads = array_slice($leads,0,50);
        return $window + ['tracking_started_at'=>$started, 'partial'=>$started>$window['start'], 'traffic'=>$traffic, 'carts'=>$carts, 'follow_up'=>$leads, 'more'=>$more];
    } catch (Throwable $e) { return $window + ['error'=>'Daily activity could not be read. Counts are unavailable, not zero.']; }
}

function hudson_report_activity_lines(array $report): array
{
    $lines = ['', 'Daily website activity — '.($report['day'] ?? '').' ('.hudson_timezone().', midnight to midnight)'];
    if (!empty($report['error'])) return array_merge($lines, [$report['error']]);
    if (!empty($report['partial'])) $lines[] = 'Partial day: tracking began '.($report['tracking_started_at'] ?? '').' UTC; earlier activity is unavailable.';
    $lines[] = 'Estimated visitor sessions: '.(int)$report['traffic']['visitors'];
    $lines[] = 'Public PHP page views: '.(int)$report['traffic']['page_views'];
    $lines[] = 'Counts use existing browser sessions; known bots, administrators, cart/account pages and static files are excluded. Bots can still be missed; new sessions can count the same person again.';
    foreach (['active_carts'=>'Carts active that day','new_carts'=>'New carts','checkout_starts'=>'First checkout visits','submitted_carts'=>'Active carts with an order submitted (not necessarily paid)','unfinished_carts'=>'Active carts still unfinished','anonymous_unfinished'=>'Unfinished carts without an identified customer'] as $key=>$label) $lines[] = $label.': '.(int)$report['carts'][$key];
    $lines[] = 'Follow-up candidates (cart completion and payment status checked at report time):';
    if (!$report['follow_up']) $lines[] = 'None with an available customer email.';
    foreach ($report['follow_up'] as $lead) {
        $items = json_decode($lead['items_json'], true) ?: [];
        $labels = array_map(static fn(array $item): string => $item['plan'] ?: str_replace('_',' ',$item['type']), $items);
        $time = (new DateTimeImmutable($lead['updated_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(hudson_timezone()))->format('m-d H:i');
        $state = $lead['order_id'] ? 'Order '.$lead['order_number'].' — '.str_replace('_',' ',$lead['status']) : 'No order submitted';
        $lines[] = '- '.$lead['email'].($lead['email_verified_at'] ? ' (verified)' : ' (email unverified)').' · Customer #'.$lead['user_id'].' · '.implode(', ', $labels).' · '.$state.' · Last activity '.$time;
    }
    if ($report['more']) $lines[] = 'Showing the 50 most recently active candidates; additional candidates are omitted.';
    $lines[] = 'Anonymous visitors have no email to report. Follow-up is manual; no customer messages are sent by this report.';
    return $lines;
}
