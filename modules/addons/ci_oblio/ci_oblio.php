<?php
/**
 * WHMCS Oblio Connect (WHMCS addon) — by Code Ignition S.R.L., MIT licence
 *
 * Proforma in Oblio when a WHMCS invoice is created, fiscal invoice (with payment and e-Factura) when it is paid,
 * cancel / storno when it is cancelled or refunded. Nothing is sent until "Enable sync" is ticked and the
 * Oblio email, API secret and CIF are filled in.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib.php';

use WHMCS\Database\Capsule;

function ci_oblio_config()
{
    return [
        'name' => 'WHMCS Oblio Connect',
        'description' => 'Sends WHMCS invoices to Oblio: proforma when created, fiscal invoice + payment + e-Factura when paid, cancel/storno when cancelled. Nothing is sent until "Enable sync" is ticked.',
        'version' => '1.2.1',
        'author' => 'Code Ignition S.R.L.',
        'fields' => [
            'enabled' => ['FriendlyName' => 'Enable sync', 'Type' => 'yesno', 'Description' => 'Tick only after "Test connection" on the addon page works.'],
            'proforma_mode' => ['FriendlyName' => 'Proforma', 'Type' => 'dropdown', 'Options' => 'Automatic,Manual', 'Default' => 'Automatic', 'Description' => 'Automatic = created in Oblio as soon as WHMCS creates the invoice. Manual = only with the "Send proforma" button on the addon page.'],
            'invoice_mode' => ['FriendlyName' => 'Fiscal invoice', 'Type' => 'dropdown', 'Options' => 'Automatic,Manual', 'Default' => 'Automatic', 'Description' => 'Automatic = issued (and emailed) in Oblio as soon as the WHMCS invoice is paid. Manual = paid invoices wait on the addon page under "Waiting for review"; check them and click "Issue" to issue and email the fiscal invoice.'],
            'email' => ['FriendlyName' => 'Oblio account email', 'Type' => 'text', 'Size' => '40', 'Description' => 'The email you log in to Oblio with (API client_id).'],
            'secret' => ['FriendlyName' => 'Oblio API secret', 'Type' => 'password', 'Size' => '50', 'Description' => 'Oblio > Setări > Date cont > API secret. It changes if you reset your Oblio password.'],
            'cif' => ['FriendlyName' => 'Company CIF', 'Type' => 'text', 'Size' => '20', 'Description' => 'Your company CIF exactly as written in Oblio.'],
            'proforma_series' => ['FriendlyName' => 'Proforma series', 'Type' => 'text', 'Size' => '10', 'Description' => 'Exact series name from Oblio (see the addon page).'],
            'invoice_series' => ['FriendlyName' => 'Invoice series', 'Type' => 'text', 'Size' => '10', 'Description' => 'Exact series name from Oblio (see the addon page).'],
            'vat_name' => ['FriendlyName' => 'VAT rate name', 'Type' => 'text', 'Size' => '20', 'Default' => 'SDD', 'Description' => 'For a non-VAT payer use the 0% rate name listed on the addon page.'],
            'vat_percent' => ['FriendlyName' => 'VAT percent', 'Type' => 'text', 'Size' => '5', 'Default' => '0'],
            'measuring_unit' => ['FriendlyName' => 'Measuring unit', 'Type' => 'text', 'Size' => '10', 'Default' => 'buc'],
            'default_language' => ['FriendlyName' => 'Language for Romanian clients', 'Type' => 'dropdown', 'Options' => 'RO,EN', 'Default' => 'RO', 'Description' => 'Clients using English or Arabic get documents in English.'],
            'email_proforma' => ['FriendlyName' => 'Email the proforma from Oblio', 'Type' => 'yesno', 'Description' => 'Leave off if WHMCS already emails the invoice.'],
            'email_invoice' => ['FriendlyName' => 'Email the fiscal invoice from Oblio', 'Type' => 'yesno', 'Default' => 'on'],
            'collect' => ['FriendlyName' => 'Record the payment in Oblio', 'Type' => 'yesno', 'Default' => 'on', 'Description' => 'Bank transfer = Ordin de plată, card gateways = Card.'],
            'efactura' => ['FriendlyName' => 'Send to e-Factura (SPV)', 'Type' => 'dropdown', 'Options' => 'companies,everyone,never', 'Default' => 'companies', 'Description' => 'companies = clients with a company name and Tax ID. Confirm B2C with your accountant.'],
            'auto_storno' => ['FriendlyName' => 'Automatic storno on refund/cancel', 'Type' => 'yesno', 'Description' => 'Off = the addon only flags it and you reverse it in Oblio.'],
            'mentions' => ['FriendlyName' => 'Mentions on documents', 'Type' => 'textarea', 'Rows' => '2', 'Description' => 'Printed on every document, e.g. "Neplătitor de TVA." for a non-VAT payer.'],
        ],
    ];
}

function ci_oblio_activate()
{
    try {
        $schema = Capsule::schema();
        if (!$schema->hasTable('mod_ci_oblio')) {
            $schema->create('mod_ci_oblio', function ($t) {
                $t->increments('id');
                $t->integer('invoiceid')->unique();
                $t->string('proforma_series', 20)->nullable();
                $t->string('proforma_number', 20)->nullable();
                $t->string('proforma_link', 255)->nullable();
                $t->string('invoice_series', 20)->nullable();
                $t->string('invoice_number', 20)->nullable();
                $t->string('invoice_link', 255)->nullable();
                $t->string('efactura', 255)->nullable();
                $t->string('status', 120)->nullable();
                $t->string('last_error', 500)->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
            });
        }
        if (!$schema->hasTable('mod_ci_oblio_kv')) {
            $schema->create('mod_ci_oblio_kv', function ($t) {
                $t->string('k', 50)->primary();
                $t->text('v')->nullable();
            });
        }
        return ['status' => 'success', 'description' => 'Oblio addon activated. Fill in the settings, run "Test connection", then tick "Enable sync".'];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'Could not create tables: ' . $e->getMessage()];
    }
}

function ci_oblio_deactivate()
{
    // Tables are kept so the invoice links are not lost.
    return ['status' => 'success', 'description' => 'Oblio addon deactivated. The sync history is kept.'];
}

function ci_oblio_output($vars)
{
    $link = $vars['modulelink'];
    $h = function ($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    };
    echo '<style>.cio td,.cio th{padding:6px 8px;border-bottom:1px solid #eee;font-size:13px}.cio .err{color:#b32d2e}.cio-box{background:#fff;border:1px solid #ddd;padding:14px;margin:0 0 16px}</style>';
    echo '<div class="cio">';

    $s = CiOblio::settings();
    $modes = ' (proforma: ' . $h(CiOblio::opt('proforma_mode', 'Automatic')) . ', invoice: ' . $h(CiOblio::opt('invoice_mode', 'Automatic')) . ')';
    $state = CiOblio::active() ? '<b style="color:#007017">ON</b>' . $modes : (CiOblio::configured() ? '<b style="color:#b26200">configured, sync OFF</b>' : '<b style="color:#b32d2e">not configured</b>');
    echo '<div class="cio-box">Status: ' . $state . ' · <a href="configaddonmods.php#ci_oblio">Settings</a> · <a href="' . $h($link) . '&a=test">Test connection</a></div>';

    $a = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : '';
    $iid = isset($_REQUEST['invoiceid']) ? (int) $_REQUEST['invoiceid'] : 0;

    if ($a === 'test') {
        echo '<div class="cio-box"><h3>Test connection</h3>';
        if (!CiOblio::configured()) {
            echo '<p class="err">Fill in email, API secret and CIF first.</p>';
        } else {
            try {
                $cif = CiOblio::opt('cif');
                $series = CiOblio::call('GET', 'nomenclature/series', ['cif' => $cif]);
                $vat = CiOblio::call('GET', 'nomenclature/vat_rates', ['cif' => $cif]);
                echo '<p style="color:#007017">Connected to Oblio.</p><p><b>Series</b> (copy the exact name into the settings):</p><ul>';
                foreach ((array) $series as $x) {
                    echo '<li>' . $h(isset($x['type']) ? $x['type'] : '') . ': <code>' . $h(isset($x['name']) ? $x['name'] : '') . '</code> (next: ' . $h(isset($x['next']) ? $x['next'] : '') . ')</li>';
                }
                echo '</ul><p><b>VAT rates</b>:</p><ul>';
                foreach ((array) $vat as $x) {
                    echo '<li><code>' . $h(isset($x['name']) ? $x['name'] : '') . '</code> — ' . $h(isset($x['percent']) ? $x['percent'] : '') . '%' . (!empty($x['default']) ? ' (default)' : '') . '</li>';
                }
                echo '</ul>';
            } catch (\Throwable $e) {
                echo '<p class="err">' . $h($e->getMessage()) . '</p>';
            }
        }
        echo '</div>';
    }

    if ($iid && in_array($a, ['proforma', 'invoice', 'cancel'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
        check_token('WHMCS.admin.default');
        if (!CiOblio::configured()) {
            echo '<div class="cio-box err">Not configured.</div>';
        } else {
            $r = CiOblio::safe($iid, function () use ($a, $iid) {
                if ($a === 'proforma') {
                    return CiOblio::proforma($iid);
                }
                if ($a === 'invoice') {
                    return CiOblio::invoice($iid);
                }
                return CiOblio::cancel($iid, 'cancelled by admin');
            });
            $row = CiOblio::row($iid);
            echo '<div class="cio-box">Invoice #' . $iid . ': ' . $h($row ? ($row->status . ($row->last_error ? ' — ' . $row->last_error : '')) : 'no result') . '</div>';
        }
    }

    echo '<div class="cio-box"><form method="post" action="' . $h($link) . '">' . generate_token('form')
        . 'WHMCS invoice # <input type="number" name="invoiceid" style="width:110px" required> '
        . '<button name="a" value="proforma" class="btn btn-default btn-sm">Send proforma</button> '
        . '<button name="a" value="invoice" class="btn btn-default btn-sm">Issue fiscal invoice</button> '
        . '<button name="a" value="cancel" class="btn btn-default btn-sm" onclick="return confirm(\'Cancel the proforma / reverse the invoice in Oblio?\')">Cancel / storno</button>'
        . '<p style="margin:8px 0 0;font-size:12px;color:#666">Use these to retry a failed sync or to push older invoices by hand.</p></form></div>';

    $issueBtn = function ($id) use ($h, $link) {
        return '<form method="post" action="' . $h($link) . '" style="display:inline">' . generate_token('form')
            . '<input type="hidden" name="invoiceid" value="' . (int) $id . '"><button name="a" value="invoice" class="btn btn-success btn-xs" onclick="return confirm(\'Issue the fiscal invoice in Oblio for WHMCS #' . (int) $id . '? This creates a numbered fiscal document.\')">Issue</button></form>';
    };
    $queued = Capsule::table('mod_ci_oblio')->where('status', CiOblio::QUEUED)->orderBy('id')->get();
    if (count($queued)) {
        echo '<div class="cio-box" style="border-color:#b26200"><h3 style="margin-top:0">Waiting for review (' . count($queued) . ')</h3><p style="font-size:12px;color:#666">Paid in WHMCS. Check the WHMCS invoice and the proforma, then click Issue: Oblio issues the fiscal invoice, records the payment, emails it and sends it to e-Factura according to the settings.</p><table class="table"><tr><th>WHMCS</th><th>Proforma</th><th>Paid</th><th></th></tr>';
        foreach ($queued as $q) {
            $pfq = $q->proforma_number ? '<a target="_blank" rel="noopener" href="' . $h($q->proforma_link) . '">' . $h($q->proforma_series . ' ' . $q->proforma_number) . '</a>' : '—';
            echo '<tr><td><a href="invoices.php?action=edit&id=' . (int) $q->invoiceid . '">#' . (int) $q->invoiceid . '</a></td><td>' . $pfq . '</td><td>' . $h($q->updated_at) . '</td><td>' . $issueBtn($q->invoiceid) . '</td></tr>';
        }
        echo '</table></div>';
    }

    $rows = Capsule::table('mod_ci_oblio')->orderBy('id', 'desc')->limit(50)->get();
    echo '<table class="table"><tr><th>WHMCS</th><th>Proforma</th><th>Invoice</th><th>e-Factura</th><th>Status</th><th>Updated</th></tr>';
    foreach ($rows as $r) {
        $pf = $r->proforma_number ? '<a target="_blank" rel="noopener" href="' . $h($r->proforma_link) . '">' . $h($r->proforma_series . ' ' . $r->proforma_number) . '</a>' : '—';
        $fc = $r->invoice_number ? '<a target="_blank" rel="noopener" href="' . $h($r->invoice_link) . '">' . $h($r->invoice_series . ' ' . $r->invoice_number) . '</a>' : '—';
        echo '<tr><td><a href="invoices.php?action=edit&id=' . (int) $r->invoiceid . '">#' . (int) $r->invoiceid . '</a></td><td>' . $pf . '</td><td>' . $fc . '</td><td>' . $h($r->efactura) . '</td><td>' . $h($r->status) . ($r->last_error ? '<br><span class="err">' . $h($r->last_error) . '</span>' : '') . '</td><td>' . $h($r->updated_at) . '</td></tr>';
    }
    if (!count($rows)) {
        echo '<tr><td colspan="6">Nothing synced yet.</td></tr>';
    }
    echo '</table></div>';
}
