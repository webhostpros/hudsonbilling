# HudsonBilling

Free billing and support software for hosting companies. Sell hosting, VPS, domains and other services, send renewal invoices, take PayPal payments and answer support tickets from one place.

## What you need

- A domain or subdomain of its own, such as billing.example.com
- PHP 8.2 or newer with MySQL, cURL, OpenSSL, mbstring, DOM, SimpleXML, Fileinfo, iconv and Zip
- An empty MySQL 8 or MariaDB 10.6 (or newer) database
- Apache with mod_rewrite and `.htaccess` turned on, or LiteSpeed. For nginx, add the lines from `nginx.conf.example`

## Install

1. Unzip the download and upload everything inside the `hudsonbilling` folder to the top folder of your site, including the hidden `.htaccess` files.
2. Open your site in a browser and fill in the setup page.
3. Add the two cron lines it shows you.
4. Open Settings in the admin area to add PayPal, your logo, terms and privacy policy.

PayPal starts in Sandbox mode, so you can place test orders before going live.

## Update

Open **Updates** in the admin area and choose **Update now**. Your files and database are backed up first, and put back if anything goes wrong. From the command line, run `php cron/update.php`.

Updates replace the program files, so changes you make to them are lost (a copy stays in `storage/backups`). Your settings, uploads and `config/local.php` are never replaced.

To update by hand, back up your files and database, upload the new files over the old ones, then open **Updates** and choose **Update database**.

## Connections

All optional, and set up in the admin area: HudsonPanel for hosting accounts, Virtualizor for VPS servers, eNom or Dynadot for domains, PowerDNS for DNS, and Telnyx or Twilio for text messages. Without them you can still take orders and set services up yourself.

## Keep safe

Back up your database and `config/local.php`. That file holds the key that unlocks saved passwords and API keys.

## License

HudsonBilling is free software under the GNU General Public License, version 3. You can use it, change it and share it. If you share a changed version, share its code under the same license. It comes with no warranty. The full text is in `LICENSE`.
