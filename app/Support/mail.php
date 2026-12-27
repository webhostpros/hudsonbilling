<?php
declare(strict_types=1);

/* The one place that sends email, so every message has the same sender and look. */
function hudson_mail(string $to, string $subject, string $plain, ?string $html = null, array $options = []): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $clean = static fn (string $value): string => trim(str_replace(["\r", "\n"], ' ', $value));
    $from = $clean((string) ($options['from'] ?? hudson_support_email()));
    $replyTo = $clean((string) ($options['reply_to'] ?? $from));
    $name = $clean((string) ($options['from_name'] ?? hudson_company()));
    $headers = [
        'MIME-Version: 1.0',
        'From: ' . mb_encode_mimeheader($name, 'UTF-8') . ' <' . $from . '>',
        'Reply-To: ' . $replyTo,
    ];
    foreach ((array) ($options['headers'] ?? []) as $header) $headers[] = $clean((string) $header);
    $plain = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $plain));
    if ($html === null) {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: quoted-printable';
        $body = quoted_printable_encode($plain);
    } else {
        $boundary = 'hudson-' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $part = static fn (string $type, string $text): string => '--' . $boundary . "\r\nContent-Type: " . $type . "; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode($text) . "\r\n";
        $body = $part('text/plain', $plain) . $part('text/html', $html) . '--' . $boundary . "--\r\n";
    }
    $sent = @mail($to, mb_encode_mimeheader($clean($subject), 'UTF-8'), $body, implode("\r\n", $headers), '-f' . $from);
    if (!$sent) error_log('HudsonBilling could not send an email: ' . $clean($subject));
    return $sent;
}

/* Flat HTML shell shared by customer emails. $body is trusted HTML. */
function hudson_mail_html(string $title, string $body, string $buttonLabel = '', string $buttonUrl = ''): string
{
    $accent = hudson_escape(hudson_setting('accent_color'));
    $button = $buttonLabel !== '' ? '<p style="margin:28px 0 12px"><a href="' . hudson_escape($buttonUrl) . '" style="display:inline-block;padding:13px 20px;border-radius:10px;background:' . $accent . ';color:#17252a;text-decoration:none;font-weight:700">' . hudson_escape($buttonLabel) . '</a></p>' : '';
    return '<!doctype html><html><body style="margin:0;background:#eef1ef;font-family:Arial,sans-serif"><div style="max-width:620px;margin:0 auto;padding:36px 22px"><div style="padding:28px;border-radius:16px;background:#17252a;color:#f7f4ed;line-height:1.7"><div style="color:' . $accent . ';font-size:13px;font-weight:700">' . hudson_escape(hudson_company()) . '</div><h1 style="margin:8px 0 12px;font-size:25px;line-height:1.3">' . hudson_escape($title) . '</h1>' . $body . $button . '</div></div></body></html>';
}
