<?php
/**
 * WHMCS Oblio Connect: WHMCS hooks (loaded only while the addon is active).
 * Every call is wrapped so an Oblio problem never blocks an order or a payment in WHMCS;
 * failures go to the Activity Log and to the addon page, where they can be retried.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib.php';

add_hook('InvoiceCreated', 1, function ($vars) {
    if (!CiOblio::active() || !CiOblio::auto('proforma_mode') || empty($vars['invoiceid'])) {
        return;
    }
    $id = (int) $vars['invoiceid'];
    CiOblio::safe($id, function () use ($id) {
        return CiOblio::proforma($id);
    });
});

add_hook('InvoicePaid', 1, function ($vars) {
    if (!CiOblio::active() || empty($vars['invoiceid'])) {
        return;
    }
    $id = (int) $vars['invoiceid'];
    CiOblio::safe($id, function () use ($id) {
        // Manual = queue it on the addon page; an admin checks it and issues it with one click.
        return CiOblio::auto('invoice_mode') ? CiOblio::invoice($id) : CiOblio::queue($id);
    });
});

add_hook('InvoiceCancelled', 1, function ($vars) {
    if (!CiOblio::active() || empty($vars['invoiceid'])) {
        return;
    }
    $id = (int) $vars['invoiceid'];
    CiOblio::safe($id, function () use ($id) {
        return CiOblio::cancel($id, 'cancelled');
    });
});

add_hook('InvoiceRefunded', 1, function ($vars) {
    if (!CiOblio::active() || empty($vars['invoiceid'])) {
        return;
    }
    $id = (int) $vars['invoiceid'];
    CiOblio::safe($id, function () use ($id) {
        return CiOblio::cancel($id, 'refunded');
    });
});

/* Client area invoice page: link to the Oblio document (fiscal invoice when paid, otherwise the proforma). */
add_hook('ClientAreaFooterOutput', 5, function ($vars) {
    try {
        if (!CiOblio::active() || (isset($vars['filename']) && $vars['filename'] !== 'viewinvoice')) {
            return '';
        }
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
        if (!$id || !$uid) {
            return '';
        }
        $own = \WHMCS\Database\Capsule::table('tblinvoices')->where('id', $id)->where('userid', $uid)->exists();
        $row = $own ? CiOblio::row($id) : null;
        if (!$row) {
            return '';
        }
        $url = $row->invoice_link ? $row->invoice_link : $row->proforma_link;
        if (!$url) {
            return '';
        }
        $lang = isset($_SESSION['Language']) ? strtolower((string) $_SESSION['Language']) : 'english';
        $labels = [
            'romanian' => [$row->invoice_link ? 'Descarcă factura fiscală' : 'Descarcă factura proformă'],
            'arabic' => [$row->invoice_link ? 'تنزيل الفاتورة الضريبية' : 'تنزيل الفاتورة المبدئية'],
        ];
        $label = isset($labels[$lang]) ? $labels[$lang][0] : ($row->invoice_link ? 'Download fiscal invoice' : 'Download proforma invoice');
        return '<div class="ci-oblio-doc" style="text-align:center;margin:16px 0"><a class="btn btn-primary" target="_blank" rel="noopener" href="'
            . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></div>';
    } catch (\Throwable $e) {
        return '';
    }
});
