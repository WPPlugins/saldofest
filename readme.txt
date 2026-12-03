=== Saldofest – DATEV Export & E-Invoices for WooCommerce ===
Contributors: saldofest
Tags: datev, buchhaltung, e-rechnung, xrechnung, zugferd
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
WC requires at least: 8.2
WC tested up to: 11.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

DATEV booking batch and e-invoices (ZUGFeRD, XRechnung) for WooCommerce – free. A paid subscription adds PayPal, Stripe, Klarna fees to the batch.

== Description ==

The free plugin turns a month of orders into a booking batch in DATEV format, with a cover sheet for your tax advisor's accounting, and, if you wish, issues your invoices as e-invoices. With the subscription, the fees and payouts of PayPal, Stripe and Klarna are added, checked against the providers' totals and delivered only after your approval. It fits when your business and your shop are based in Germany, you sell in euros, your tax advisor imports the booking batch with DATEV and your financial year is the calendar year. **The plugin's screens are in German.**

Also after the fact: each of the last 24 completed months as a booking batch, plus an annual package (Jahrespaket) per year for your tax advisor. Free.

**What the free plugin does – inside your shop:**

* **Booking export in DATEV format:** One click creates a month's booking batch – the text file (EXTF-CSV) your tax advisor reads into DATEV. Revenue is split by tax rate; refunds are separate counter-entries (Gegenbuchungen) instead of deductions; the document field (Belegfeld) carries the invoice number, or the order number as long as you do not issue invoices. A cover sheet (Begleitblatt) shows your tax advisor the account mapping and the totals. A checklist (Prüfliste) stops faulty files before they are written.
* **Outgoing e-invoices:** ZUGFeRD 2.5 in the EN 16931 profile – an ordinary PDF invoice with the invoice data embedded in machine-readable form – and, if you switch it on, XRechnung 3.0.2 for orders with a buyer reference (Käuferreferenz; for public authorities the Leitweg-ID). Every invoice number is assigned exactly once; if an invoice fails, no gap is left. A jump forward you set yourself is logged (Ereignisprotokoll). Before it is sent, every invoice is checked against the XML schema of its profile and against Saldofest's own rules (mandatory details, totals, tax categories). Cancellations get their own number. The invoice is attached once to the first order email after it is issued – without the checkbox „Rechnung der Bestellbestätigungs-Mail anhängen“ (tab E-Rechnung) it goes out as an email of its own.
* **Document image package (Belegbilder-Paket):** If Saldofest issues your invoices, the export also builds a ZIP file with the booking batch, the invoice images and a mapping file. Your tax advisor transfers it unpacked with DATEV Belegtransfer, DATEV's program for transferring documents; once the batch is imported and the booking information is written back, the images are attached to the bookings. This needs a document store for you in DATEV Unternehmen online (Belege online); without one, your tax advisor imports the batch only. If another invoice plugin keeps issuing your invoices, there is no package: it is built only from invoices Saldofest issued.

**What the optional paid service adds (app.saldofest.de):**

The fees become booking lines on the accounts you set – your tax advisor decides how they are booked. The service also adds an inbox for incoming e-invoices that keeps every original unchanged, the monthly routine with delivery to your tax advisor, and an archive of your monthly closings while your contract runs; the account and its archive are deleted 90 days after the end of your contract – the end of the paid period or of the trial, not the day you cancel –, with a warning by email beforehand.

Prices: Starter €19 net per month (1 shop), Business €39 net per month (up to 5 shops), plus VAT and for businesses only, cancellable monthly. Each shop can test the service once for 14 days free of charge, without payment details: the trial starts when you start it with the button in the Saldofest app or when you first connect PayPal, Stripe or Klarna, whichever comes first, and it ends by itself. A subscription is only ever booked explicitly in the app. Prices and details: https://saldofest.de/preise/ – terms of use: https://saldofest.de/agb/

The service is optional. Without it, the plugin sends nothing to Saldofest on its own, and data leaves your shop only by email through your own shop's mail route: invoices to your customers, a notice to your site's admin address, and a problem report if you send one yourself. Everything the plugin sends, and what the service receives on servers in Germany, is listed in the section External services below.

**Limits:** Saldofest is no accounting software and no tax advice, nothing is booked directly in DATEV, and it does not support every shop. The FAQ „What does Saldofest not do?“ lists every limit; what each one means for you and your tax advisor: https://saldofest.de/fuer-wen/

**Privacy:** All free features run inside your shop. Your invoices with customer data stay there as long as you do not explicitly switch on the transfer of invoice images – that switch is off by default. Revoking it while your shop is connected deletes the images already transferred within 24 hours; once the shop is disconnected, you delete them in the Saldofest app (Einstellungen · Shops · „Rechnungsbilder löschen“). Details and data processing agreement: https://saldofest.de/datenschutz/

**Trademarks:** DATEV is a registered trademark of DATEV eG, Nuremberg. Saldofest has no business connection with DATEV eG and is neither certified nor supported by it; the plugin creates files in DATEV format. Other names mentioned belong to their owners.

== Installation ==

1. **Install the plugin** – in the WordPress admin under Plugins → Add New Plugin, search for Saldofest, install and activate it. Alternatively upload the ZIP file under Plugins → Add New Plugin → Upload Plugin (Plugin hochladen).
2. **Run the setup** – after activation an assistant under WooCommerce → Saldofest guides you through five steps: firm details (Kanzleidaten: adviser and client number), chart of accounts (SKR03 or SKR04), revenue accounts per tax rate, accounts per payment method, and a summary. Each step offers the DATEV standard suggestions; you only change what your tax advisor wants differently.
3. **Create the first booking batch** – in the tab Export choose a completed month (the last 24 are offered) and press „Monat anzeigen“. The checklist shows first what a clean batch still lacks (for more than 2,000 orders in a month it calculates only when you press the button). Red points (Rote Punkte) stop the export until they are resolved – with two exceptions nobody can fix in the shop: orders in a foreign currency and orders with a data error in the shop (tax data that do not fit together; WooCommerce no longer lets you edit a completed order). You can release both deliberately; the batch is then written without these orders, and the cover sheet lists them so that your tax advisor books them individually. Yellow notes (Gelbe Hinweise) stop nothing – they are there for you to read before you pass the batch on. As long as adviser and client number are missing, a yellow note stays, and the file is written anyway.
4. **Optional: set up e-invoices** – in the tab E-Rechnung a second assistant guides you through it: who issues your shop's invoices, your invoice details (Rechnungsangaben) and a test invoice. Only then does Saldofest issue invoices.
5. **Optional: connect the service** – the paid reconciliation is connected in the tab Abgleich. Without this step, the plugin sends nothing to Saldofest on its own.

**Requirements:** WordPress 6.5 or later, WooCommerce 8.2 or later, PHP 8.1 or later, 64-bit (recommended: 8.4 or 8.6; see the FAQ). The booking export needs the PHP extension `mbstring`, the connection to the Saldofest app `openssl`, the e-invoice and the document image package also `dom`, `libxml`, `simplexml`, `zlib`, `zip` and `gd`. Almost every host has them; if one is missing, the plugin says so on activation and names it. Without the others the booking export keeps working, so the plugin does not switch itself off. As database MySQL or MariaDB, as WordPress itself requires: with the SQLite integration (WordPress Playground, Studio) the export runs, but it cannot keep two simultaneous runs of the same month apart.

**Storage:** All files of the plugin are stored under `wp-content/uploads/saldofest`, protected by guard files and random file names. If your server does not read `.htaccess` (nginx, OpenLiteSpeed without rewrite, IIS), you can store them outside the web root: `define( 'SALDOFEST_STORAGE_DIR', '/home/kunde/saldofest-ablage' );` in `wp-config.php`, before you export for the first time. If files already exist under `uploads/saldofest`, move the folder's contents along; the database stores only the path inside the storage.

**Updating:** WordPress offers new versions of Saldofest under Dashboard → Updates and Plugins → Installed Plugins; update there. If you ever install a ZIP file by hand, upload it like the first under Plugins → Add New Plugin → Upload Plugin and choose „Aktuelle Version durch hochgeladene ersetzen“ (Replace current with uploaded); your settings, invoices and exports are kept. Do not delete the plugin first: deleting it disconnects the Saldofest app, and with „Einstellungen und Ereignisprotokoll mit entfernen.“ ticked it also removes your settings.

**Uninstalling:** Deleting the plugin does not delete your data, but it disconnects the Saldofest app. To delete the settings and the event log as well, tick „Einstellungen und Ereignisprotokoll mit entfernen.“ in the tab Einstellungen first. Issued invoices, created booking batches and the invoice number sequence remain in any case – invoices are vouchers and booking batches are records within the meaning of § 147 AO.

== External services ==

The booking export, the e-invoices and the document image package are created in your shop, and without a connected account the plugin sends nothing to Saldofest on its own – only a problem report you submit yourself under „Problem melden“ goes to support@saldofest.de. Issued invoices go to your customers by email, through your own shop's mail route; every email and request the plugin makes besides the service is listed under Further outgoing connections below.

If you connect the paid reconciliation service **Saldofest** (provider, address and representation: https://saldofest.de/impressum/), the plugin talks to two addresses by default:

* **https://api.saldofest.de** – the service's API, **the only server the plugin sends data to**; emails go separately through your shop's mail route (see Further outgoing connections). Every request carries headers: shop ID, time and signature, the version of the terms, and a control value assigned by the service by which it recognises a copy or a restored backup of your shop.
* **https://app.saldofest.de** – the service's web interface. The plugin only links to it; it does not call it itself.

Both addresses can be overridden in `wp-config.php` with the constants `SALDOFEST_API_URL` and `SALDOFEST_APP_URL`.

Legal documents of the service: terms of use https://saldofest.de/agb/ – privacy policy https://saldofest.de/datenschutz/ – data processing agreement https://saldofest.de/avv/

The plugin lists every single value, occasion by occasion, in German under Hilfe & Diagnose → „Was Saldofest an die Saldofest-App überträgt“. In short:

1. **When connecting** – once, when you press a connect button in the tab Abgleich. You sign in to the Saldofest app or create an account there; you do not enter your password in the shop. Sent: your site and shop address, the return address into your WordPress admin, a PKCE value, your shop's name, the environment type (for example production or staging), plugin and WooCommerce versions and the settings from point 3. While you approve, the service asks your shop once whether it lodged this request – through the WordPress REST API, at your shop's address with `?rest_route=/saldofest/v1/nachweis/` and the request's ID; the plugin answers only with that ID and the PKCE value from the request. If a security plugin, password protection or bot protection blocks this address, the shop is still connected, but the app lists it as not verified („nicht nachgewiesen“) and a delivery to your accountant says that Saldofest could not check whether the shop belongs to your account: allow the address, disconnect under Einstellungen and connect again in the tab Abgleich. Right after a new shop is connected, the orders of the four most recently started months follow once, as under point 2.
2. **When an order changes, and daily as a check** – a status change, a refund, a correction, moving an order to the trash or deleting it permanently is queued at once, regardless of the order's age, and sent with the next run of the WordPress scheduler (WP-Cron), which runs with page views: usually within minutes, in a quiet shop later. Without the scheduler nothing is sent; the plugin says so in the tab Abgleich. Sent per order: order ID and number, invoice number and date, status, currency, times, totals with tax and shipping, payment method and the provider's transaction references, the country codes of billing and shipping address, whether the order is VAT-exempt and whether a buyer's VAT ID is present, a check mark derived from the order key (not the key itself), and the refunds. For a permanently deleted order only its ID and check mark.
3. **When you save the settings** – your accounting setup: chart of accounts, adviser and client number, revenue, payment and fee accounts, the small business regulation (Kleinunternehmerregelung), whether the invoice module is on, and the release of invoice images.
4. **Once a day as a completeness check** – per month: counts, totals and a one-way checksum of the month's orders; if a month differs, the plugin answers the follow-up question with order IDs, modification times and totals of that month.
5. **Only after your explicit release: invoice images.** The switch „Rechnungsbilder übertragen“ is off by default. Switched on, the plugin sends the invoice PDFs – with the names, addresses and items of your customers and, in the embedded invoice data, their email address and VAT ID – also for the current month and the three months before. Revoking the switch while the shop is connected deletes them on the server within 24 hours; once it is disconnected, you delete them in the Saldofest app (Einstellungen · Shops · „Rechnungsbilder löschen“).
6. **For every completed month: the month state** – the booking lines exactly as in the DATEV batch (including the buyer's VAT ID for EU business customers), the checklist points and the revenue part of the cover sheet.
7. **Hourly: a report** – plugin, WooCommerce, WordPress and PHP versions, the address of your WordPress admin, the release of invoice images and the state of the months and booking batches the plugin knows.
8. **Requests without order data** – when you open the tab Abgleich or load a booking batch of the service there, when you renew the access key, when you disconnect, and when you delete the plugin while it is connected (the service then revokes the shop's access).

**Not transferred:** product names, and names, addresses and email addresses of your customers – except inside the invoice images you release under point 5.

= Further outgoing connections =

The plugin loads no fonts, scripts or images from other servers and sends no usage data. Besides the service API above, it makes one request and sends three kinds of email, all through your own shop:

* **A request to your own shop** – when you open Hilfe & Diagnose, at most once a day, the plugin fetches a test file from its storage folder through your shop's own address, to check that the folder cannot be read from the web. Nothing goes to any other server.
* **Invoices to your customers** – once you switch on the invoice module, attached to your shop's order emails or as an email of their own (see the FAQ „How do my customers get the invoice?“).
* **A notice to your site's admin email address** – if Saldofest pauses because the installation runs under a different address or environment, at most once a day until you confirm it.
* **A problem report you send yourself** – if you submit the form „Problem melden“ under Hilfe & Diagnose, your message goes as an email through your own shop's mail route to support@saldofest.de – with what you write, the chosen category, your reply address if you give one, the plugin and WordPress versions and a random case id that the confirmation shows you; the diagnostic file is not attached automatically.

== Liability and warranty ==

Saldofest is free software under the GNU GPL, version 2 or later; the GPL disclaims warranty to the extent permitted by applicable law (sections 11 and 12). For users in Germany the following rule applies, and its German wording governs:

**Haftung und Gewährleistung für das Plugin.** Saldofest überlässt Ihnen das Plugin unentgeltlich. Für Schäden aus seiner Nutzung haften wir nur bei Vorsatz und grober Fahrlässigkeit, für Sach- und Rechtsmängel nur, wenn wir einen Mangel arglistig verschwiegen haben (§§ 521, 523, 524 BGB). Nutzen Sie das Plugin im Zusammenhang mit dem kostenpflichtigen Dienst (Übertragung von Bestellungen, Einstellungen, Kontenzuordnung und Belegen an den Dienst) oder läuft für Ihr Konto ein Abonnement des Dienstes, gilt für Schäden aus der Nutzung des Plugins statt des vorigen Satzes § 13 der Nutzungsbedingungen des Dienstes entsprechend; so bestimmt es deren § 2 Abs. 5. Unberührt bleiben die Haftung für Schäden aus der Verletzung des Lebens, des Körpers oder der Gesundheit und die Haftung nach dem Produkthaftungsgesetz. Prüfen Sie Buchungsstapel und Rechnungen, bevor Sie sie an Ihre Kanzlei oder Ihre Kundschaft weitergeben.

In English: Saldofest provides the plugin to you free of charge. For users in Germany, the German wording above governs; for the plugin on its own it restates the statutory rules for gifts (§§ 521, 523, 524 BGB). We are liable for damage from its use only for intent and gross negligence, and for defects in quality or title only if we fraudulently concealed them. If you use the plugin in connection with the paid service (transferring orders, settings, account mapping and documents to the service), or while a subscription to the service runs, § 13 of the service's terms of use applies accordingly to damage from using the plugin, instead of the preceding sentence, as § 2 (5) of those terms provides. Liability for injury to life, body or health and liability under the German Product Liability Act remain unaffected. Check booking batches and invoices before you pass them on to your tax advisor or your customers.

== Frequently Asked Questions ==

= What does it cost? =

The plugin is free: the booking export, the e-invoices and the document image package cost nothing and need no account. Only the optional reconciliation service costs money – Starter €19 net per month for 1 shop, Business €39 net per month for up to 5 shops, plus VAT and for businesses only, cancellable monthly, with a 14-day trial without payment details. Current prices: https://saldofest.de/preise/

= Does Saldofest change my shop? =

The booking export only reads your orders, tax rates and payment methods; it changes none of them. Saldofest keeps its own database tables and the folder `wp-content/uploads/saldofest`. Only the invoice module, once you switch it on, acts towards your customers: it attaches invoices to order emails. Without a connected account, the plugin sends nothing to Saldofest on its own; only a problem report you submit yourself under „Problem melden“ goes to support@saldofest.de.

= Will my tax advisor accept the file? =

Your tax advisor imports it like any booking batch in DATEV format, and the cover sheet shows which accounts were used. Every mapping can be changed under Einstellungen. Talk to your tax advisor before the first month: they decide which accounts are booked and from which month on they take the batch. Sample files – a booking batch and its cover sheet – are at https://saldofest.de/fuer-steuerberater/#beispiele.

= What does Saldofest not do? =

* **No accounting software:** Saldofest keeps no ledgers; it prepares your shop data for bookkeeping.
* **No tax advice:** what is right for tax purposes is decided by your tax advisor.
* **No access to your tax advisor's systems:** nothing is booked directly in DATEV; you hand over a file that your tax advisor imports.
* **No VAT return:** Saldofest files nothing with the tax office.
* **No Peppol access:** e-invoices go out by email, not through an invoice network; an XRechnung for a public authority you upload to its invoice portal yourself.
* **Incoming invoices only as PDF or XML attachments:** the receiving address of the paid service takes invoices that arrive as a PDF or XML attachment, also inside a forwarded email; an invoice in the body of an email, behind a download link or in a ZIP archive does not arrive, and nothing is received through Peppol.
* **No delivery notes, pro-forma invoices or payment reminders:** Saldofest issues invoices and cancellation invoices only.
* **No point-of-sale till, no cash receipts:** cash takings and till systems are out of scope.
* **Marketplaces:** orders that exist only on Amazon, eBay or another marketplace are not read, and a shop that is itself a multi-vendor marketplace (Dokan, MultiVendorX and others) is not supported.
* **Other shop systems:** Shopify, Shopware and others are not supported.
* **Foreign currency:** your shop must sell in euros.
* **Non-calendar financial year:** your financial year must be the calendar year.
* **Other charts of accounts:** only the DATEV charts SKR03 and SKR04.
* **Individual customer accounts:** bookings go against the account of the payment method, not against an account per customer.
* **One collective customer account:** not supported either; sales run through a clearing account per payment method.
* **Very large months:** a month that would need more than 99,997 booking lines is stopped instead of producing a batch DATEV would cut off.
* **New vehicles to customers in other EU countries:** the special rules for these sales are not covered.
* **One payment account for several shops:** a PayPal, Stripe or Klarna account is reconciled for exactly one shop.
* **Payment data from before connecting:** a newly connected PayPal, Stripe or Klarna account is read from the start of the third full month before.
* **WooPayments and payment methods settled by other providers** (for example Mollie, Unzer, Payone): their sales are in the booking batch, their fees and payouts are not reconciled.
* **Kustom Checkout (formerly Klarna Checkout):** not reconciled; Klarna Payments is.

What each limit means for you and for your tax advisor: https://saldofest.de/fuer-wen/

= Does Saldofest book directly into DATEV? =

No; it creates a file in DATEV format that your tax advisor imports. That is deliberate: no access to your tax advisor's systems, no partnership needed, full control with your tax advisor.

= I pay VAT on received payments (cash accounting, § 20 UStG). Does that work? =

Yes. The booking batch dates each order on the day of its payment as WooCommerce records it – for card and PayPal the order day, for prepayment the day you confirm the receipt. If payment comes before delivery, VAT arises with the payment, under cash and accrual accounting alike. Without a recorded payment, the order day counts. One limit remains: for purchase on account, instalments and cash on delivery, WooCommerce usually records the payment as soon as the order goes into processing, although VAT only arises with delivery (accrual accounting) or with the receipt of payment (cash accounting under § 20 UStG). If a month boundary lies in between, discuss the cut-off with your tax advisor; the cover sheet names the counting rule of the batch, not which orders were paid on account, in instalments or on delivery.

= I use a rare payment method – is it supported? =

By the booking export, yes: every payment method in your orders is mapped and has its lines in the booking batch – even one whose plugin was uninstalled long ago, and orders WooCommerce keeps without any payment method (created in the order admin, for example). The automatic fee reconciliation reads the payout data of Stripe, PayPal and Klarna – the providers with a suitable interface. Payments through other providers appear in full in the batch; only their fees are booked by your tax advisor from the bank statement, as before.

= Is this GoBD-compliant? =

Saldofest creates traceable exports: the cover sheet names the SHA-256 checksum of the booking batch, so your tax advisor can check that the file they import is unchanged. Responsibility for the proper bookkeeping stays with your business alone, even if your tax advisor does the bookkeeping (GoBD margin no. 21); the cover sheet documents the mapping, the totals and the counting rule of a batch, and it does not replace a procedural documentation (GoBD margin no. 151 ff.). Saldofest stores invoices and booking batches in the web space of your shop. You must keep them in Germany or another EU state, in a third country only with permission of the tax office (§ 14b para. 2 and 5 UStG, § 146 para. 2a and 2b AO). If your host's server is outside the EU, keep a copy in Germany or clarify the permission with your tax advisor.

= How long must I keep invoices and exports – and may I delete them afterwards? =

Invoices and booking vouchers eight years, books and records ten years (§ 147 AO, § 14b UStG). The period starts at the end of the year in which the document was created and can run longer as long as the tax office may still amend the tax assessment – if in doubt, ask your tax advisor. Saldofest deletes none of it, not even on uninstalling. Once a period has expired, you must delete invoices with names and addresses of your customers (Art. 17 GDPR). The first periods for vouchers from Saldofest end at the end of 2034; before then the plugin will get a way to delete expired years in order. If you delete by hand earlier, the daily archive check warns that vouchers are missing – after an expired period that is expected.

= What happens to my data during reconciliation? =

Basic order data, your tax advisor settings and, for every completed month, the month state – the booking lines as they appear in the DATEV batch – are transferred to servers in Germany; no product names, no names and no addresses of your customers. From your payment services the service fetches payments, fees and payouts; with a payment, Stripe also delivers the buyer's name, email address and card details, of which the service reads only the identifiers of the payment and stores nothing else. In addition the plugin reports hourly with its versions, and every order carries a check mark of its order key. Invoice images go along only if you switch on „Rechnungsbilder übertragen“ under Einstellungen · Freigabe der Rechnungsbilder – it is off by default. Revoking it while the shop is connected deletes them within 24 hours; once it is disconnected, you delete them in the Saldofest app (Einstellungen · Shops · „Rechnungsbilder löschen“). „Verbindung trennen“ in the tab Abgleich ends every transfer. Every address the plugin talks to is listed in the section External services; details: privacy policy and data processing agreement.

= My tax advisor wants individual debtor accounts per customer – is that possible? =

The booking batch deliberately works without individual debtor accounts: every booking runs against the account of the payment method; the number in the document field keeps every voucher traceable (common practice for shop interfaces with hundreds of customers); the page for tax advisors (saldofest.de/fuer-steuerberater/) explains the model to your tax advisor, with sample batches.

= Does Saldofest issue e-invoices (ZUGFeRD/XRechnung)? =

Yes, in the free plugin. Outgoing, Saldofest issues ZUGFeRD 2.5 in the EN 16931 profile (PDF/A-3 with embedded invoice data) and, if you switch it on, XRechnung 3.0.2 for orders with a buyer reference – for public authorities the Leitweg-ID; before it is sent, every invoice is checked against the XML schema of its profile and against Saldofest's own rules (mandatory details, totals, tax categories). Federal authorities accept invoices only through their invoice portal (OZG-RE), states and municipalities through their own portals – an email to the authority is not enough there. You download the XRechnung for this in the tab E-Rechnung, in the invoice, with the button XML and submit it in the portal. Incoming e-invoices are received by the paid service under a receiving address of its own; it keeps the original unchanged while your subscription runs, after the end of the contract 90 days remain for the full export, and the statutory retention stays with you. The obligation applies only between businesses in Germany: every business must be able to receive e-invoices since 2025, small businesses included; issuing them is required for supplies from 2027 for businesses with more than €800,000 total turnover in the previous year, for supplies from 2028 for all others. E-invoices are not required for invoices to consumers, for small amounts up to €250 and from small businesses. For the obligation to issue, the year of the supply counts first. In addition, the invoice itself has a deadline: by law, a conventional invoice for a supply made in 2026 must be transmitted by 31 December 2026 (§ 27 para. 38 No. 1 UStG); the Federal Ministry of Finance still accepts it if it is issued and transmitted by 30 June 2027 (its questions and answers on e-invoicing, question 11).

= How do my customers get the invoice? =

It is attached to the first email your shop sends the customer about the order after the invoice is issued – usually the order confirmation, in shops with Germanized the email „Zahlung erhalten“. Later status emails, for example for „Abgeschlossen“, do not carry it again, so a business customer's invoice inbox does not read it twice. If no such email follows, Saldofest sends the invoice as an email of its own, at the earliest six minutes after issuing, with the next run of the WordPress scheduler. If you prefer to send the invoice separately from the order emails, untick the checkbox under Versand in E-Rechnung · Rechnungsangaben: Saldofest then sends the invoice once as an email of its own to the order's email address.

= Are the parts my customers see accessible? =

What Saldofest shows your customers, depending on your settings: at checkout the fields „USt-IdNr.“, „Leitweg-ID / Käuferreferenz“ and „E-Mail für Rechnungen“, plus „Firmenname“ when your shop hides the company field, with the messages about these fields; on the order confirmation and at the order in their account the link „Rechnung … herunterladen“, for an XRechnung also „als XRechnung (XML)“; in the order list of their account the button „Rechnung“; in the order email a sentence about the invoice and the invoice as an attachment, otherwise an invoice email of its own; an error page when an invoice link is no longer valid; and the PDF invoice itself. The checkout fields are labelled WooCommerce fields with their hints tied to the field. The PDF invoice is PDF/A-3b with document language and title but without structure tags: a screen reader reads it as text without table structure; the complete invoice data is machine-readable in the embedded XML. Whether the German Accessibility Act (BFSG) applies to your shop depends on your business – micro-enterprises with fewer than ten employees and annual turnover or balance sheet total of at most two million euros are exempt (§ 2 No. 17, § 3 (3) BFSG). If it applies, check your shop as a whole, these parts included.

= I already use an invoice plugin (Germanized Pro, PDF Invoices …). What happens to the numbers? =

Every order gets exactly one invoice, and no invoice number may exist twice. Saldofest recognises the known invoice plugins and asks once during setup who issues the shop's invoices; if the other plugin attaches invoices to customer emails itself, Saldofest holds back its own so that nobody gets two. If the other plugin stays in charge, Saldofest issues no invoices and keeps using the order number in the document field – the booking export and the reconciliation work as before, but there is no document image package, because it is built only from invoices Saldofest issued. Invoices outside the shop you keep writing in your accounting program – with a number sequence of their own, for example a different prefix.

= Which PHP version should my shop have? =

Saldofest runs on PHP 8.1 or later with 64 bits and is tested at both ends of the range it supports, 8.1 and 8.6, and at the recommended 8.4: the complete test suite runs on all three with every change, byte for byte against the same reference files, and before every release the packaged plugin is loaded and creates a document. The versions in between (8.2, 8.3, 8.5) do not run through the test line; they lie between tested versions. Versions after PHP 8.6 are not tested yet. **Recommended: 8.4 or 8.6** – not out of taste, but because of a deadline: of the tested versions only these two still receive security fixes, 8.4 until 31 December 2028 and 8.6 until 31 December 2030. PHP 8.1 has received none since 31 December 2025, 8.2 receives them only until 31 December 2026 and the untested 8.3 until 31 December 2027 (source: php.net/supported-versions.php, retrieved 27 November 2026). A shop that processes accounting data should run a version that still receives fixes.

The minimum stays 8.1 because widespread German hosts ship it – you do not have to change host to be able to export. WordPress shows your version under Tools → Site Health → Info; almost every host lets you switch it in the customer menu.

= I have a test copy of my shop. What do I need to do there? =

Usually nothing: Saldofest recognises a copy under a different address by itself. There it assigns no invoice numbers, sends no invoices and transfers nothing to your Saldofest account; a notice in the WordPress admin says so.

The simplest is to deactivate Saldofest in the copy – deactivate, not delete. If a copy runs under the same address as the real shop, for example a local copy with a redirected address, Saldofest cannot tell it from the real shop; there, deleting would revoke the real shop's access in your Saldofest account.

= How do the bundled libraries get into the package? =

Composer fetches them, and php-scoper moves them under the namespace prefix `Saldofest\Vendor`. Nothing is minified or obfuscated; files that no path of the plugin reaches (tests, examples, command-line tools, validators) are left out. The Composer manifest and the lock file of that build – every package with its exact version and source – ship as `vendor-prefixed/composer.json` and `vendor-prefixed/composer.lock`; `composer.json` in the plugin folder describes the development setup (tests, coding standard, static analysis).

= I found a security vulnerability. Where do I report it? =

Write to security@saldofest.de, or report it through Patchstack, Wordfence or WPScan. We confirm receipt within three working days and usually fix a confirmed vulnerability within 30 days. The rules are at https://saldofest.de/sicherheit/ (section „Eine Lücke gefunden?“). Reports in English are welcome at the same address.

== Bundled third-party components ==

Saldofest ships **14 libraries** under GPL-compatible licenses – thirteen permissive, one under the LGPL-2.1 (setasign/tfpdf), whose section 3 allows distributing it under the GPL version 2 or later – and **one font** under the SIL Open Font License 1.1, which is not compatible with the GPL: the font ships as separate files with its own license text next to the code, not built into it, and stays under the OFL. The list with version and license ships in the package as `NOTICE`, the license text of each library in its directory. The plugin is distributed under the GNU GPL, version 2 or later.

* **horstoeko/zugferd** (MIT) with its dependencies – creates the e-invoice; the namespaces are prefixed so that a second plugin with the same library causes no fatal error.
* **setasign/tfpdf** (LGPL-2.1) – sets the invoice in Unicode („Łukasz“, „Σοφία“). License text: `vendor-prefixed/vendor/setasign/tfpdf/LICENSE-LGPL-2.1.txt`.
* **Liberation Sans 2.1.5** (SIL Open Font License 1.1) – the font of the invoice PDF, which PDF/A-3 requires to be embedded. License text and origin: `fonts/LICENSE-OFL-1.1.txt` and `fonts/README.md`.

== Screenshots ==

1. After the export: „Ihr Buchungsstapel ist fertig.“ – the booking batch (Buchungsstapel), the cover sheet (Begleitblatt) and the Belegbilder-Paket to download
2. Export – checklist (Prüfliste) and preview for a completed month, before the file is written
3. Setup (Einrichtung), step 3 – every tax rate (Steuersatz) gets its revenue account (Erlöskonto), suggested after the DATEV standard
4. E-invoice (E-Rechnung) – the first invoice is issued as ZUGFeRD, checked and delivered
5. The paid reconciliation (Abstimmung) – the Klarna payout, its fees and the differences of a month, delivered to the accountant

== Changelog ==

= 1.0.0 =
* First release: booking export in DATEV format (EXTF) with checklist and cover sheet, e-invoices ZUGFeRD 2.5 / XRechnung 3.0.2 in which every invoice number is assigned exactly once, document image package for DATEV Belegtransfer, optional reconciliation service for PayPal, Stripe and Klarna.

== Upgrade Notice ==

= 1.0.0 =
First release.
