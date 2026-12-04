# WHMCS Oblio Connect

A WHMCS addon module that keeps your [Oblio.eu](https://www.oblio.eu) invoicing in sync with WHMCS. It is built for Romanian companies that bill through WHMCS and issue their legal documents (proformas, fiscal invoices, e-Factura) in Oblio.

Made and used in production by [Code Ignition S.R.L.](https://codeignition.eu)

## What it does

| WHMCS event | Oblio |
|---|---|
| Invoice created | Proforma (optionally emailed to the client by Oblio) |
| Invoice paid | Fiscal invoice from that proforma, payment recorded (bank transfer → *Ordin de plată*, card gateways → *Card*), sent to **RO e-Factura (SPV)** |
| Invoice cancelled | Proforma cancelled |
| Invoice refunded / cancelled after invoicing | Flagged for a manual reversal, or an automatic **storno** if enabled |

You can set each document type to run automatically or by hand:

- **Proforma: Automatic / Manual**
- **Fiscal invoice: Automatic / Manual**. In Manual mode, paid invoices wait under **Waiting for review** on the addon page. Check the invoice, then click **Issue** to issue and email it.

If Oblio has a problem, WHMCS keeps working: orders and payments still go through. Errors are written to the Activity Log, the Module Log and the addon page, and you can retry from there.

### Other details

- **Idempotency:** every request carries an idempotency key (`whmcs-proforma-{id}`, `whmcs-invoice-{id}`), so retries never create duplicate documents.
- **Client mapping:** a client with a company name and a Tax ID is sent to Oblio as a company (CIF, VAT payer when the CIF starts with RO). Everyone else is sent as an individual with the code `WHMCS-{clientId}`.
- **Discounts:** negative WHMCS lines (promotions) are sent as Oblio discount lines.
- **Language:** Romanian clients get documents in RO. Everyone else gets them in EN.
- **Client area:** the invoice page shows a "Download fiscal invoice / proforma" button that opens the Oblio document.

## Requirements

- WHMCS 8.x or 9.x, PHP 7.4+ with cURL
- An Oblio account with API access (Oblio → *Setări* → *Date cont* → API secret)

## Installation

1. Copy `modules/addons/ci_oblio/` into your WHMCS installation.
2. Go to **System Settings → Addon Modules** and activate **WHMCS Oblio Connect**. Give your admin role access.
3. Fill in the Oblio email, API secret and company CIF.
4. Open **Addons → WHMCS Oblio Connect → Test connection**. It lists your Oblio series and VAT rates. Copy the exact names into the settings:
   - proforma series
   - invoice series
   - VAT rate name and percent (`SDD` / 0 for a non-VAT payer)
5. Test on one real invoice with **Send proforma**, then use **Cancel / storno**.
6. Tick **Enable sync**.

Turn off the WHMCS emails *Invoice Created* and *Invoice Payment Confirmation* if Oblio emails the documents, so clients do not get two documents.

## Settings

| Setting | Meaning |
|---|---|
| Enable sync | Master switch for the automatic hooks (the manual buttons always work) |
| Proforma / Fiscal invoice | Automatic or Manual |
| Oblio account email / API secret | API credentials (`client_id` / `client_secret`) |
| Company CIF | Your CIF exactly as in Oblio |
| Proforma series / Invoice series | Exact series names from Oblio |
| VAT rate name / percent | e.g. `Normala` / 21, or `SDD` / 0 for a non-VAT payer |
| Measuring unit | Default `buc` |
| Language for Romanian clients | RO or EN |
| Email the proforma / fiscal invoice from Oblio | Oblio sends the document to the client |
| Record the payment in Oblio | Adds the collection (*încasare*) to the fiscal invoice |
| Send to e-Factura (SPV) | `companies` (company name + Tax ID), `everyone` or `never` |
| Automatic storno on refund/cancel | Off = flag only |
| Mentions on documents | Printed on every document, e.g. "Neplătitor de TVA." |

The internal module name is `ci_oblio`. Its tables are `mod_ci_oblio` (sync history) and `mod_ci_oblio_kv` (API token cache). Deactivating the addon keeps both tables.

## Notes

- Oblio's API is rate-limited (about 30 document creations per 100 seconds).
- Check with your accountant before sending B2C invoices to e-Factura (`everyone`).
- This module is not affiliated with Oblio Software SRL or WHMCS Limited.

## License

MIT. See [LICENSE](LICENSE).
