<?php
/**
 * WHMCS Oblio Connect: shared helpers.
 * WHMCS invoice created  -> Oblio proforma
 * WHMCS invoice paid     -> Oblio fiscal invoice (from the proforma) + payment (collect) + e-Factura (optional)
 * WHMCS invoice cancelled/refunded -> proforma cancelled / invoice reversed (storno)
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

class CiOblio
{
    const MODULE = 'ci_oblio';
    const API = 'https://www.oblio.eu/api/';

    /** @var array|null */
    private static $settings = null;

    /* ------------------------------------------------------------ settings */

    public static function settings()
    {
        if (self::$settings === null) {
            self::$settings = [];
            try {
                foreach (Capsule::table('tbladdonmodules')->where('module', self::MODULE)->get() as $row) {
                    self::$settings[$row->setting] = $row->value;
                }
            } catch (\Throwable $e) {
            }
        }
        return self::$settings;
    }

    public static function opt($key, $default = '')
    {
        $s = self::settings();
        return (isset($s[$key]) && $s[$key] !== '') ? $s[$key] : $default;
    }

    public static function on($key)
    {
        $v = self::opt($key, '');
        return $v === 'on' || $v === '1' || $v === 'yes';
    }

    public static function configured()
    {
        return self::opt('email') !== '' && self::opt('secret') !== '' && self::opt('cif') !== '';
    }

    /** Automatic or Manual for proforma_mode / invoice_mode (missing = Automatic). */
    public static function auto($key)
    {
        return strtolower(self::opt($key, 'Automatic')) !== 'manual';
    }

    public static function active()
    {
        return self::on('enabled') && self::configured();
    }

    /* ------------------------------------------------------------ storage */

    public static function row($invoiceId)
    {
        return Capsule::table('mod_ci_oblio')->where('invoiceid', (int) $invoiceId)->first();
    }

    public static function save($invoiceId, array $data)
    {
        $data['updated_at'] = date('Y-m-d H:i:s');
        if (self::row($invoiceId)) {
            Capsule::table('mod_ci_oblio')->where('invoiceid', (int) $invoiceId)->update($data);
        } else {
            $data['invoiceid'] = (int) $invoiceId;
            $data['created_at'] = $data['updated_at'];
            Capsule::table('mod_ci_oblio')->insert($data);
        }
    }

    public static function kvGet($key)
    {
        $r = Capsule::table('mod_ci_oblio_kv')->where('k', $key)->first();
        return $r ? $r->v : null;
    }

    public static function kvSet($key, $value)
    {
        if (Capsule::table('mod_ci_oblio_kv')->where('k', $key)->exists()) {
            Capsule::table('mod_ci_oblio_kv')->where('k', $key)->update(['v' => $value]);
        } else {
            Capsule::table('mod_ci_oblio_kv')->insert(['k' => $key, 'v' => $value]);
        }
    }

    public static function log($action, $request, $response, $invoiceId = 0)
    {
        if (function_exists('logModuleCall')) {
            logModuleCall(self::MODULE, $action, $request, $response, '', [self::opt('secret')]);
        }
        if ($invoiceId && is_string($response) && $response !== '') {
            // nothing else; the row keeps the last error
        }
    }

    /* ------------------------------------------------------------ HTTP */

    private static function token($force = false)
    {
        $cached = self::kvGet('token');
        if (!$force && $cached) {
            $t = json_decode($cached, true);
            if (is_array($t) && !empty($t['access_token']) && (int) $t['expires_at'] > time() + 60) {
                return $t['access_token'];
            }
        }
        $ch = curl_init(self::API . 'authorize/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['client_id' => self::opt('email'), 'client_secret' => self::opt('secret')]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode((string) $body, true);
        if ($code !== 200 || empty($j['access_token'])) {
            self::log('authorize', ['client_id' => self::opt('email')], $code . ' ' . $err . ' ' . $body);
            throw new \Exception('Oblio login failed (HTTP ' . $code . '). Check the email and API secret in the addon settings.');
        }
        $exp = isset($j['expires_in']) ? (int) $j['expires_in'] : 3600;
        self::kvSet('token', json_encode(['access_token' => $j['access_token'], 'expires_at' => time() + $exp]));
        return $j['access_token'];
    }

    public static function call($method, $path, $data = null, $retry = true)
    {
        $token = self::token();
        $url = self::API . ltrim($path, '/');
        if ($method === 'GET' && is_array($data) && $data) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($data);
        }
        $ch = curl_init($url);
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($method !== 'GET' && $data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        self::log($method . ' ' . $path, $data, $code . ' ' . $err . ' ' . $body);
        if ($code === 401 && $retry) {
            self::token(true);
            return self::call($method, $path, $data, false);
        }
        $j = json_decode((string) $body, true);
        if ($code !== 200 || !is_array($j)) {
            $msg = is_array($j) && isset($j['statusMessage']) ? $j['statusMessage'] : ('HTTP ' . $code . ' ' . $err);
            throw new \Exception('Oblio: ' . $msg);
        }
        return isset($j['data']) ? $j['data'] : $j;
    }

    /* ------------------------------------------------------------ mapping */

    private static function lang($whmcsLang)
    {
        $whmcsLang = strtolower((string) $whmcsLang);
        if ($whmcsLang === 'romanian' || $whmcsLang === '') {
            return self::opt('default_language', 'RO');
        }
        return 'EN'; // Oblio has no Arabic; English for everyone else
    }

    private static function client($c)
    {
        $taxId = strtoupper(trim(preg_replace('/\s+/', '', (string) (isset($c['tax_id']) ? $c['tax_id'] : ''))));
        $company = trim((string) (isset($c['companyname']) ? $c['companyname'] : ''));
        $name = $company !== '' ? $company : trim((isset($c['firstname']) ? $c['firstname'] : '') . ' ' . (isset($c['lastname']) ? $c['lastname'] : ''));
        $country = isset($c['countryname']) && $c['countryname'] !== '' ? $c['countryname'] : (isset($c['countrycode']) ? $c['countrycode'] : '');
        $client = [
            'name' => $name,
            'address' => trim((isset($c['address1']) ? $c['address1'] : '') . ' ' . (isset($c['address2']) ? $c['address2'] : '')),
            'state' => isset($c['state']) ? (string) $c['state'] : '',
            'city' => isset($c['city']) ? (string) $c['city'] : '',
            'country' => $country,
            'email' => isset($c['email']) ? (string) $c['email'] : '',
            'phone' => isset($c['phonenumberformatted']) ? (string) $c['phonenumberformatted'] : (isset($c['phonenumber']) ? (string) $c['phonenumber'] : ''),
            'save' => 1,
        ];
        if ($company !== '' && $taxId !== '') {
            $client['cif'] = $taxId;
            $client['vatPayer'] = (strpos($taxId, 'RO') === 0) ? 1 : 0;
        } else {
            $client['code'] = 'WHMCS-' . (int) (isset($c['id']) ? $c['id'] : (isset($c['userid']) ? $c['userid'] : 0));
        }
        return $client;
    }

    public static function isCompany($c)
    {
        return trim((string) (isset($c['companyname']) ? $c['companyname'] : '')) !== '' && trim((string) (isset($c['tax_id']) ? $c['tax_id'] : '')) !== '';
    }

    private static function products($inv, $currency)
    {
        $out = [];
        $items = isset($inv['items']['item']) ? $inv['items']['item'] : [];
        foreach ($items as $it) {
            $amount = (float) $it['amount'];
            if (abs($amount) < 0.005) {
                continue;
            }
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string) $it['description'])));
            if ($amount < 0) {
                // promotions / discounts in WHMCS are negative lines: Oblio wants a discount line instead
                $out[] = ['name' => mb_substr($desc !== '' ? $desc : 'Discount', 0, 250), 'discount' => round(abs($amount), 2), 'discountType' => 'valoric'];
                continue;
            }
            $out[] = [
                'name' => mb_substr($desc !== '' ? $desc : 'Servicii', 0, 250),
                'price' => round($amount, 2),
                'quantity' => 1,
                'measuringUnit' => self::opt('measuring_unit', 'buc'),
                'currency' => $currency,
                'vatName' => self::opt('vat_name', 'SDD'),
                'vatPercentage' => (float) self::opt('vat_percent', '0'),
                'vatIncluded' => 1,
                'productType' => 'Serviciu',
            ];
        }
        return $out;
    }

    private static function load($invoiceId)
    {
        $inv = localAPI('GetInvoice', ['invoiceid' => (int) $invoiceId]);
        if (!isset($inv['result']) || $inv['result'] !== 'success') {
            throw new \Exception('WHMCS invoice #' . $invoiceId . ' not found.');
        }
        $cl = localAPI('GetClientsDetails', ['clientid' => (int) $inv['userid'], 'stats' => false]);
        if (!isset($cl['result']) || $cl['result'] !== 'success') {
            throw new \Exception('WHMCS client #' . $inv['userid'] . ' not found.');
        }
        $c = isset($cl['client']) && is_array($cl['client']) ? array_merge($cl, $cl['client']) : $cl;
        $currency = isset($c['currency_code']) && $c['currency_code'] !== '' ? $c['currency_code'] : 'EUR';
        return [$inv, $c, $currency];
    }

    private static function base($inv, $c, $currency, $series)
    {
        return [
            'cif' => self::opt('cif'),
            'client' => self::client($c),
            'seriesName' => $series,
            'language' => self::lang(isset($c['language']) ? $c['language'] : ''),
            'currency' => $currency,
            'precision' => 2,
            'products' => self::products($inv, $currency),
            'mentions' => trim(self::opt('mentions', '') . ' WHMCS #' . (int) $inv['invoiceid']),
            'orderNumber' => 'WHMCS-' . (int) $inv['invoiceid'],
        ];
    }

    /* ------------------------------------------------------------ actions */

    public static function proforma($invoiceId)
    {
        $row = self::row($invoiceId);
        if ($row && $row->proforma_number) {
            return $row;
        }
        list($inv, $c, $currency) = self::load($invoiceId);
        if ((float) $inv['total'] <= 0) {
            self::save($invoiceId, ['status' => 'skipped (zero total)']);
            return self::row($invoiceId);
        }
        if (isset($inv['status']) && in_array($inv['status'], ['Cancelled', 'Draft'], true)) {
            throw new \RuntimeException('WHMCS invoice is ' . $inv['status'] . ', no proforma sent.');
        }
        $data = self::base($inv, $c, $currency, self::opt('proforma_series'));
        $data['issueDate'] = substr((string) $inv['date'], 0, 10);
        $data['dueDate'] = substr((string) $inv['duedate'], 0, 10);
        $data['sendEmail'] = self::on('email_proforma') ? 1 : 0;
        $data['idempotencyKey'] = 'whmcs-proforma-' . (int) $invoiceId;
        $res = self::call('POST', 'docs/proforma', $data);
        self::save($invoiceId, [
            'proforma_series' => isset($res['seriesName']) ? $res['seriesName'] : '',
            'proforma_number' => isset($res['number']) ? (string) $res['number'] : '',
            'proforma_link' => isset($res['link']) ? $res['link'] : '',
            'status' => 'proforma',
            'last_error' => null,
        ]);
        return self::row($invoiceId);
    }

    const QUEUED = 'paid — fiscal invoice waiting for review';

    /** Manual mode: remember that the WHMCS invoice was paid, without issuing anything in Oblio. */
    public static function queue($invoiceId)
    {
        $row = self::row($invoiceId);
        if ($row && $row->invoice_number) {
            return $row;
        }
        self::save($invoiceId, ['status' => self::QUEUED, 'last_error' => null]);
        return self::row($invoiceId);
    }

    private static function collectType($gateway)
    {
        $gateway = strtolower((string) $gateway);
        if (strpos($gateway, 'bank') !== false || strpos($gateway, 'transfer') !== false) {
            return 'Ordin de plata';
        }
        if (strpos($gateway, 'paypal') !== false) {
            return 'Alta incasare banca';
        }
        return 'Card';
    }

    public static function invoice($invoiceId)
    {
        $row = self::row($invoiceId);
        if ($row && $row->invoice_number) {
            return $row;
        }
        list($inv, $c, $currency) = self::load($invoiceId);
        if ((float) $inv['total'] <= 0) {
            self::save($invoiceId, ['status' => 'skipped (zero total)']);
            return self::row($invoiceId);
        }
        $pfCancelled = $row && strpos((string) $row->status, 'proforma cancelled') !== false;
        if ((!$row || !$row->proforma_number) && !$pfCancelled) {
            try {
                $row = self::proforma($invoiceId);
            } catch (\Throwable $e) {
                // an invoice can still be issued without a proforma
            }
        }
        $data = self::base($inv, $c, $currency, self::opt('invoice_series'));
        $paidDate = isset($inv['datepaid']) && substr((string) $inv['datepaid'], 0, 4) !== '0000' ? substr((string) $inv['datepaid'], 0, 10) : date('Y-m-d');
        $data['issueDate'] = $paidDate;
        $data['sendEmail'] = self::on('email_invoice') ? 1 : 0;
        $data['idempotencyKey'] = 'whmcs-invoice-' . (int) $invoiceId;
        if ($row && $row->proforma_number && !$pfCancelled) {
            $data['referenceDocument'] = ['type' => 'Proforma', 'seriesName' => $row->proforma_series, 'number' => (int) $row->proforma_number];
        }
        if (self::on('collect')) {
            $tx = '';
            if (isset($inv['transactions']['transaction']) && is_array($inv['transactions']['transaction'])) {
                $last = end($inv['transactions']['transaction']);
                $tx = isset($last['transid']) ? (string) $last['transid'] : '';
            }
            $data['collect'] = [
                'type' => self::collectType(isset($inv['paymentmethod']) ? $inv['paymentmethod'] : ''),
                'documentNumber' => $tx !== '' ? mb_substr($tx, 0, 40) : ('WHMCS-' . (int) $invoiceId),
                'value' => round((float) $inv['total'], 2),
                'issueDate' => $paidDate,
            ];
        }
        $res = self::call('POST', 'docs/invoice', $data);
        $upd = [
            'invoice_series' => isset($res['seriesName']) ? $res['seriesName'] : '',
            'invoice_number' => isset($res['number']) ? (string) $res['number'] : '',
            'invoice_link' => isset($res['link']) ? $res['link'] : '',
            'status' => 'invoiced',
            'last_error' => null,
        ];
        self::save($invoiceId, $upd);
        $mode = self::opt('efactura', 'companies');
        if ($upd['invoice_number'] !== '' && ($mode === 'everyone' || ($mode === 'companies' && self::isCompany($c)))) {
            try {
                $e = self::call('POST', 'docs/einvoice', ['cif' => self::opt('cif'), 'seriesName' => $upd['invoice_series'], 'number' => (int) $upd['invoice_number']]);
                self::save($invoiceId, ['efactura' => is_array($e) ? (isset($e['text']) ? $e['text'] : json_encode($e)) : (string) $e]);
            } catch (\Throwable $ex) {
                self::save($invoiceId, ['efactura' => 'error: ' . $ex->getMessage()]);
            }
        }
        return self::row($invoiceId);
    }

    public static function cancel($invoiceId, $reason)
    {
        $row = self::row($invoiceId);
        if (!$row) {
            return null;
        }
        $cif = self::opt('cif');
        if ($row->invoice_number) {
            if (!self::on('auto_storno')) {
                self::save($invoiceId, ['status' => 'invoiced — ' . $reason . ' in WHMCS: reverse it in Oblio by hand']);
                return self::row($invoiceId);
            }
            list($inv, $c, $currency) = self::load($invoiceId);
            $res = self::call('POST', 'docs/invoice', [
                'cif' => $cif,
                'client' => self::client($c),
                'seriesName' => self::opt('invoice_series'),
                'language' => 'RO',
                'referenceDocument' => ['type' => 'Factura', 'seriesName' => $row->invoice_series, 'number' => (int) $row->invoice_number, 'refund' => 1],
                'idempotencyKey' => 'whmcs-storno-' . (int) $invoiceId,
            ]);
            self::save($invoiceId, ['status' => 'reversed (storno ' . (isset($res['seriesName']) ? $res['seriesName'] : '') . ' ' . (isset($res['number']) ? $res['number'] : '') . ')']);
        } elseif ($row->proforma_number && strpos((string) $row->status, 'proforma cancelled') === false) {
            self::call('PUT', 'docs/proforma/cancel', ['cif' => $cif, 'seriesName' => $row->proforma_series, 'number' => (int) $row->proforma_number]);
            self::save($invoiceId, ['status' => 'proforma cancelled']);
        }
        return self::row($invoiceId);
    }

    /** Runs an action and stores any error on the row instead of breaking WHMCS. */
    public static function safe($invoiceId, $fn)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            try {
                self::save($invoiceId, ['last_error' => mb_substr($e->getMessage(), 0, 500)]);
            } catch (\Throwable $e2) {
            }
            if (function_exists('logActivity')) {
                logActivity('Oblio sync failed for invoice #' . (int) $invoiceId . ': ' . $e->getMessage());
            }
            return null;
        }
    }
}
