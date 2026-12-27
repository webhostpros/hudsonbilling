<?php
declare(strict_types=1);

/** A shared view of the report for HTML and plain-text email. No collectors run here. */
function hudson_automation_email_content(string $status, array $details): array
{
    $activity = $details['daily_activity'] ?? [];
    $items = [];
    $add = static function (int $priority, string $title, string $summary, string $action, array $notes = [], bool $failure = true) use (&$items): void {
        $items[] = compact('priority', 'title', 'summary', 'action', 'notes', 'failure');
    };
    $alerts = (array) ($details['monitors']['alerts'] ?? []);
    foreach ($alerts as $alert) {
        $add(($alert['status'] ?? '') === 'down' ? 10 : 30, (string) ($alert['name'] ?? 'System check'), (string) ($alert['summary'] ?? 'Check needs attention.'), 'Review this check in the admin area under Monitors.', array_values(array_filter([(string) ($alert['detail'] ?? ''), (string) ($alert['metric'] ?? '')])));
    }
    foreach ((array) ($details['issues'] ?? []) as $issue) {
        $add(20, 'Automation needs attention', (string) $issue, 'Review the affected account or service in the admin area before retrying.');
    }
    foreach ((array) ($details['provider_tests'] ?? []) as $name => $result) {
        if ($result !== 'failed') continue;
        // Provider failures can already be described by an automation issue or monitor.
        $existing = implode(' ', (array) ($details['issues'] ?? [])).' '.implode(' ', array_column($alerts, 'name'));
        if (stripos($existing, (string) $name) !== false) continue;
        $add(20, ucfirst((string) $name).' connection failed', 'The provider connection check did not pass.', 'Check the provider connection and its private settings in the admin area.');
    }
    if ($status === 'failed') {
        $add(5, 'Nightly automation did not complete', 'Some scheduled work may not have run.', 'Review the private automation log and resolve the failed step before retrying.');
    }
    if (!empty($activity['error'])) {
        $add(35, 'Daily activity is unavailable', (string) $activity['error'], 'Check the report tables and database access. These counts are unknown, not zero.');
    }
    if ($status === 'warning' && !array_filter($items, static fn(array $item): bool => $item['failure'])) {
        $add(30, 'Recorded nightly warning', 'The run recorded a warning without a specific check diagnostic.', 'Review the private nightly log for the affected step.');
    }
    usort($items, static fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);
    $failures = count(array_filter($items, static fn(array $item): bool => $item['failure']));
    $maintenance = count($items) - $failures;
    $hasActivity = isset($activity['traffic'], $activity['carts']) && empty($activity['error']);
    $metric = static fn(string $group, string $key): string => $hasActivity ? number_format((int) ($activity[$group][$key] ?? 0)) : '—';
    $leads = $hasActivity ? (array) ($activity['follow_up'] ?? []) : [];
    $cards = [
        ['label'=>'Visitors', 'value'=>$metric('traffic', 'visitors'), 'caption'=>'Estimated browser sessions'],
        ['label'=>'Page views', 'value'=>$metric('traffic', 'page_views'), 'caption'=>'Public PHP pages'],
        ['label'=>'Active carts', 'value'=>$metric('carts', 'active_carts'), 'caption'=>$hasActivity ? $metric('carts', 'new_carts').' new carts' : 'Activity unavailable'],
        ['label'=>'Checkout starts', 'value'=>$metric('carts', 'checkout_starts'), 'caption'=>'First checkout visits'],
        ['label'=>'Orders submitted', 'value'=>$metric('carts', 'submitted_carts'), 'caption'=>'From active carts; may be unpaid'],
        ['label'=>'Unfinished carts', 'value'=>$metric('carts', 'unfinished_carts'), 'caption'=>'Current status at report time'],
    ];
    $day = (string) ($activity['day'] ?? '');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone(hudson_timezone()));
    $heading = $failures ? 'Needs attention' : ($maintenance ? 'Maintenance to plan' : 'All checks clear');
    if (!$details) $heading = 'Report data unavailable';
    $coverage = [];
    if (!empty($activity['partial'])) $coverage[] = 'Partial coverage: tracking began '.(string) ($activity['tracking_started_at'] ?? 'during this reporting period').' UTC. Earlier activity is unavailable.';
    $coverage[] = 'Visitor estimates use browser sessions. Known bots and administrators are excluded; some bots may be missed and one person can have multiple sessions. Account/cart pages and static files are excluded from page views.';
    $coverage[] = 'Cart completion and payment status are checked when the report is generated. Anonymous carts have no email address. Follow-up is manual.';
    return compact('items', 'failures', 'maintenance', 'cards', 'leads', 'heading', 'coverage', 'hasActivity') + [
        'day'=>$date ? $date->format('F j, Y') : 'Reporting day unavailable',
        'followUpCount'=>$hasActivity ? (count($leads).(!empty($activity['more']) ? '+' : '')) : '—',
        'anonymous'=>$hasActivity ? $metric('carts', 'anonymous_unfinished') : '—',
        'partial'=>!empty($activity['partial']), 'more'=>!empty($activity['more']),
        'healthy'=>isset($details['monitors']['counts']['up']) ? (int) $details['monitors']['counts']['up'] : null,
        'inactive'=>(int) ($details['monitors']['counts']['inactive'] ?? 0),
        'billing'=>$details['billing_readiness'] ?? [],
    ];
}

function hudson_automation_email_lead(array $lead): array
{
    $items = json_decode((string) ($lead['items_json'] ?? '[]'), true) ?: [];
    static $names = null;
    $names ??= array_column(hudson_database()->query('SELECT slug, name FROM service_plans')->fetchAll(), 'name', 'slug');
    $products = [];
    foreach ($items as $item) $products[] = $names[$item['plan'] ?? ''] ?? (($item['plan'] ?? '') ?: str_replace('_', ' ', (string) ($item['type'] ?? 'Product')));
    try {
        $time = (new DateTimeImmutable((string) ($lead['updated_at'] ?? ''), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(hudson_timezone()))->format('M j, g:i A');
    } catch (Throwable $e) { $time = 'Time unavailable'; }
    return ['email'=>(string) ($lead['email'] ?? ''), 'customer'=>(int) ($lead['user_id'] ?? 0), 'verified'=>!empty($lead['email_verified_at']), 'products'=>implode(', ', $products), 'time'=>$time,
        'state'=>!empty($lead['order_id']) ? 'Order '.($lead['order_number'] ?? $lead['order_id']).' · '.str_replace('_', ' ', (string) ($lead['status'] ?? '')) : 'Checkout unfinished · No order submitted'];
}

function hudson_automation_email_text(string $status, array $details, string $note = ''): string
{
    $view = hudson_automation_email_content($status, $details);
    $lines = [hudson_company().' daily report', $view['day'].' · '.hudson_timezone(), $view['heading']];
    if ($note !== '') $lines[] = $note;
    $lines[] = $view['failures'].' check issues · '.$view['maintenance'].' maintenance items · '.$view['followUpCount'].' follow-up candidates';
    if ($view['partial']) $lines[] = 'Partial-day activity coverage; see reporting notes.';
    foreach ($view['cards'] as $card) $lines[] = $card['label'].': '.$card['value'].' — '.$card['caption'];
    $lines[] = '\nCustomer follow-up';
    if (!$view['hasActivity']) $lines[] = 'Follow-up data unavailable.';
    elseif (!$view['leads']) $lines[] = 'No unfinished carts or unpaid orders with an available customer email.';
    foreach ($view['leads'] as $row) {
        $lead = hudson_automation_email_lead($row);
        $lines[] = $lead['email'].' · Customer #'.$lead['customer'].($lead['verified'] ? ' · Email verified' : ' · Email unverified').'\n'.$lead['products'].'\n'.$lead['state'].'\nLast activity: '.$lead['time'];
    }
    if ($view['more']) $lines[] = 'Showing the 50 most recently active follow-up candidates.';
    $lines[] = 'Unfinished anonymous carts: '.$view['anonymous'];
    $billing = $view['billing'];
    if (!empty($billing['invoices_due_14_days']) || !empty($billing['domains_expiring_30_days'])) $lines[] = '\nUpcoming renewals\nInvoices due within 14 days: '.(int) ($billing['invoices_due_14_days'] ?? 0).'\nDomains expiring within 30 days: '.(int) ($billing['domains_expiring_30_days'] ?? 0);
    if ($view['items']) {
        $lines[] = '\nWhat needs attention — in priority order';
        foreach ($view['items'] as $index => $item) $lines[] = ($index + 1).'. '.$item['title'].'\n'.$item['summary'].'\nNext step: '.$item['action'].($item['notes'] ? '\n'.implode('\n', $item['notes']) : '');
    }
    $lines[] = '\nReporting notes\n'.implode('\n', $view['coverage']);
    return str_replace('\\n', "\n", implode("\n", $lines));
}

function hudson_automation_email_html(string $status, array $details, string $note = ''): string
{
    $view = hudson_automation_email_content($status, $details);
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $orange = hudson_setting('accent_color');
    $tone = $view['failures'] ? '#a32d24' : ($view['maintenance'] ? '#895400' : '#17634b');
    $box = static function (string $label, string $value, string $caption, string $color = '#172a35', bool $hero = false) use ($e): string {
        return '<td class="card-cell" width="50%" valign="top" style="padding:6px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" '.($hero ? 'height="180" ' : '').'style="background:#f1f4f6;border-radius:12px'.($hero ? ';height:180px' : '').'"><tr><td valign="top" style="padding:20px"><p style="margin:0 0 10px;color:#56636d;font-size:12px;font-weight:bold;letter-spacing:.7px;text-transform:uppercase">'.$e($label).'</p><p style="margin:0 0 8px;color:'.$color.';font-size:32px;line-height:1.12;font-weight:bold">'.$e($value).'</p><p style="margin:0;font-size:12px;color:#64717b;line-height:1.5">'.$e($caption).'</p></td></tr></table></td>';
    };
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>Daily report</title><style>@media only screen and (max-width:520px){.hero-card{height:auto!important}.email-pad{padding:24px 16px!important}.card-cell{display:block!important;width:auto!important}.email-title{font-size:28px!important}}a{color:#a94e00}</style></head><body style="margin:0;padding:0;background:#edf1f4;color:#172a35;font-family:Arial,Helvetica,sans-serif"><div style="display:none;max-height:0;overflow:hidden;opacity:0">'.$e($view['heading'].' · '.$view['followUpCount'].' customer follow-up candidates.').'</div><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#edf1f4"><tr><td align="center" style="padding:24px 8px"><table role="presentation" width="680" cellpadding="0" cellspacing="0" style="width:100%;max-width:680px;background:#ffffff;border-radius:16px"><tr><td class="email-pad" style="padding:36px 32px"><p style="margin:0 0 20px;color:'.$orange.';font-size:14px;font-weight:bold;">'.$e(hudson_company()).'</p><h1 class="email-title" style="margin:0 0 8px;font-size:34px;line-height:1.15;color:#172a35">Your daily report</h1><p style="margin:0 0 24px;color:#64717b;font-size:14px">'.$e($view['day']).' &middot; '.$e(hudson_timezone()).'</p>';
    if ($note !== '') $html .= '<p style="margin:0 0 20px;padding:14px 16px;background:#fff6e7;border-radius:10px;font-size:12px;line-height:1.6;color:#73501f">'.nl2br($e($note)).'</p>';
    $checks = $view['failures'].' check issue'.($view['failures'] === 1 ? '' : 's').' · '.$view['maintenance'].' maintenance item'.($view['maintenance'] === 1 ? '' : 's');
    if ($view['healthy'] !== null) $checks .= ' · '.$view['healthy'].' monitors healthy';
    $html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'.$box('Priority overview', $view['heading'], $checks, $tone, true).$box('Customer follow-up', (string) $view['followUpCount'], 'Unfinished carts or unpaid orders with an email', $orange, true).'</tr></table>';
    $html .= '<h2 style="margin:28px 6px 6px;font-size:20px">Website &amp; cart activity</h2><p style="margin:0 6px 12px;font-size:12px;line-height:1.6;color:#64717b">Previous calendar day, midnight to midnight.'.($view['partial'] ? ' <strong style="color:#895400">Partial-day coverage.</strong>' : '').'</p><table role="presentation" width="100%" cellspacing="0" cellpadding="0">';
    foreach (array_chunk($view['cards'], 2) as $row) {
        $html .= '<tr>';
        foreach ($row as $card) $html .= $box($card['label'], $card['value'], $card['caption']);
        $html .= '</tr>';
    }
    $html .= '</table><h2 style="margin:30px 6px 12px;font-size:20px">Customer follow-up</h2>';
    if (!$view['hasActivity']) $html .= '<p style="margin:0 6px 12px;color:#895400;font-size:14px">Follow-up data is unavailable. See the issue details below.</p>';
    elseif (!$view['leads']) $html .= '<p style="margin:0 6px 12px;font-size:14px;line-height:1.65;color:#64717b">No unfinished carts or unpaid orders with an available customer email.</p>';
    foreach ($view['leads'] as $row) {
        $lead = hudson_automation_email_lead($row);
        $email = $e($lead['email']);
        if (filter_var($lead['email'], FILTER_VALIDATE_EMAIL)) $email = '<a href="mailto:'.$e(rawurlencode($lead['email'])).'" style="color:#a94e00;text-decoration:none">'.$email.'</a>';
        $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px;background:#fff6e7;border-radius:12px"><tr><td style="padding:18px;overflow-wrap:anywhere;word-break:break-word"><p style="margin:0 0 7px;font-size:16px;font-weight:bold">'.$email.'</p><p style="margin:0 0 8px;font-size:12px;color:#73501f">Customer #'.$lead['customer'].' &middot; '.($lead['verified'] ? 'Email verified' : 'Email unverified').'</p><p style="margin:0 0 6px;font-size:14px;line-height:1.6">'.$e($lead['products']).'<br>'.$e($lead['state']).'</p><p style="margin:0;font-size:12px;color:#64717b">Last activity: '.$e($lead['time']).'</p></td></tr></table>';
    }
    $html .= '<p style="margin:10px 6px 0;color:#64717b;font-size:12px;line-height:1.6">'.$e($view['anonymous']).' unfinished anonymous carts. Follow-up is manual.'.($view['more'] ? ' Showing the 50 most recently active candidates.' : '').'</p>';
    $billing = $view['billing'];
    if (!empty($billing['invoices_due_14_days']) || !empty($billing['domains_expiring_30_days'])) {
        $html .= '<h2 style="margin:30px 6px 12px;font-size:20px">Upcoming renewals</h2><p style="margin:0 6px;font-size:14px;line-height:1.7">Invoices due in 14 days: <strong>'.(int) ($billing['invoices_due_14_days'] ?? 0).'</strong><br>Domains expiring in 30 days: <strong>'.(int) ($billing['domains_expiring_30_days'] ?? 0).'</strong></p>';
    }
    if ($view['items']) {
        $html .= '<h2 style="margin:36px 6px 6px;font-size:22px">What needs attention</h2><p style="margin:0 6px 18px;color:#64717b;font-size:12px">Technical details, highest priority first.</p>';
        foreach ($view['items'] as $index => $item) {
            $color = $item['failure'] ? '#a32d24' : '#895400';
            $html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 18px"><tr><td style="padding:18px;background:#f7f8fa;border-radius:12px;overflow-wrap:anywhere;word-break:break-word"><p style="margin:0 0 8px;color:'.$color.';font-size:11px;font-weight:bold;letter-spacing:.8px;text-transform:uppercase">'.($index + 1).' &middot; '.($item['failure'] ? 'Check issue' : 'Maintenance').'</p><h3 style="margin:0 0 9px;font-size:17px;line-height:1.4">'.$e($item['title']).'</h3><p style="margin:0 0 12px;color:#52616c;font-size:14px;line-height:1.65">'.$e($item['summary']).'</p><p style="margin:0;font-size:14px;line-height:1.65"><strong>Next step:</strong> '.$e($item['action']).'</p>';
            foreach ($item['notes'] as $detail) $html .= '<p style="margin:10px 0 0;font-size:12px;line-height:1.65;color:#64717b">'.$e($detail).'</p>';
            $html .= '</td></tr></table>';
        }
    }
    $html .= '<p style="margin:24px 6px"><a href="'.$e(hudson_site_url(hudson_admin_url())).'" style="display:inline-block;padding:12px 18px;background:#172a35;color:#ffffff;border-radius:8px;text-decoration:none;font-size:13px;font-weight:bold">Open admin</a></p><p style="margin:28px 6px 8px;color:#64717b;font-size:11px;font-weight:bold;letter-spacing:.8px;text-transform:uppercase">Reporting notes</p>';
    foreach ($view['coverage'] as $line) $html .= '<p style="margin:0 6px 8px;color:#78838d;font-size:11px;line-height:1.65">'.$e($line).'</p>';
    $html .= '</td></tr></table></td></tr></table></body></html>';
    return $html;
}
