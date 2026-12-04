# Spiral Forms

A lightweight WordPress forms plugin built to replace WPForms across Spiral Media's client sites.

## Features (v0.10)

- **Form builder** (Spiral Forms → Add New): add, edit, reorder (drag or arrows), duplicate, and remove fields
- **Fields:** Name (one box, or first + last), Email, Phone, Single-line text, Paragraph, Dropdown, Checkboxes, Multiple choice, Number (min/max), Date, US Address, File Upload
- **File uploads:** set the allowed types, size per file and number of files for each field. Files are **private**: they're stored under `uploads/spiral-forms/` in random folders with web access denied, and only a logged-in admin can download them (links appear in the entry and in the email). Each notification can optionally attach the files (20 MB total). Script and web file types are always blocked, and file contents are checked against the extension. Deleting an entry deletes its files. On Nginx hosts, the `.htaccess` block doesn't apply, but the folder names still can't be guessed
- **Show/hide rules:** show or hide a field when other fields match (is, is not, contains, empty, not empty; all or any). Hidden fields are skipped by validation and left out of entries and emails
- **No page reload on submit** (AJAX), with inline errors. Without JavaScript, the form posts normally
- **Embed:** shortcode `[spiral_form id="123"]` or the **Spiral Form** block in the editor
- **Validation:** required fields plus type checks (email, phone, number range, real dates, allowed choices), all checked on the server
- **Email notifications:** as many as you want per form (admin and autoresponder are set up by default), HTML emails, smart tags
- **Smart tags:** `{field:ID}`, `{all_fields}`, `{form_name}`, `{site_name}`, `{site_url}`, `{admin_email}`, `{page_url}`, `{entry_id}`, `{date}`, `{user_ip}`, `{payment_total}`, `{payment_id}`
- **Confirmation:** show a message (smart tags work) or redirect to a URL. Uses Post/Redirect/Get, so refreshing the page doesn't send the form twice
- **Entries:** saved to the `wp_spiral_forms_entries` table. The admin list has filter, search, unread badges, bulk actions and a single-entry view. An optional per-form setting deletes entries after N days
- **Spam folder:** flagged submissions go to Entries → Spam with the reason they were caught, and nothing is emailed. **Not spam** moves one back; **Not spam + send emails** also sends the notifications that were held back. Spam is deleted after 30 days (adjustable). Obvious bots can be kept or thrown away (setting)
- **Content filter** (Settings → Content filter): catches SEO / web-design / marketing pitches that get past CAPTCHAs because a person or a captcha-solver filled them in. Blocked words & phrases (whole words, any capitals, pre-filled with common solicitation terms), too many links, throwaway email domains, and countries (via Cloudflare's `CF-IPCountry` header). Caught senders see the normal thank-you message, so spammers aren't tipped off. The default list also covers pitches aimed at law firms (lenders and case funding, sellers of signed cases and leads, medical record review services, "AI search" visibility offers, Calendly booking links). When an update adds new default phrases, they are merged into a site's saved list once, so sites that customised their list still get them
- **Dashboard widget:** a "Spiral Forms" box on the WordPress Dashboard (admins only) with a daily entries chart, entries / unread / spam-blocked totals, and each form's count for the period and all time. Pick last 7, 30 or 90 days (remembered per user). It also shows when older signups are still being sent to Mailchimp. Hide it, or move it, like any dashboard box (Screen Options)
- **CSV export** for each form (Excel-friendly UTF-8, protected against formula injection)
- **Custom Captcha field:** a math question ("8 + 12 = ?", using +, − or ×) or your own Question & Answer pairs. The answer is never in the page: the form carries a signed, expiring, single-use token that the server checks. A fresh question loads on every page view, so cached pages are fine, and after a wrong answer. It's always required, can't be hidden by show/hide rules, and is never saved or emailed. The WPForms importer converts WPForms' Custom Captcha fields.
- **Spam:** honeypot plus signed minimum-fill-time check (under 3 seconds = bot), always on. The time stamp is refreshed on page load, so cached pages are covered too. **Cloudflare Turnstile** keys can go in `wp-config.php` (`SPIRAL_FORMS_TURNSTILE_SITE_KEY`, `SPIRAL_FORMS_TURNSTILE_SECRET_KEY`) for copy-paste rollout across sites. A setting decides what happens if Cloudflare or Google is unreachable (ask to retry, or let the message through). Each form can switch the CAPTCHA and the content filter off. Optional **Cloudflare Turnstile**, **reCAPTCHA v2** (checkbox) or **reCAPTCHA v3** (invisible, with a score threshold), set in Settings
- **Mailchimp:** add submitters to an audience, with field mapping, tags, double opt-in and a consent box (covered below)
- **Stripe payments** (one-time card payments), covered below
- **WPForms importer** (Spiral Forms → Import), covered below
- **Self-hosted updates** from this private repo's GitHub Releases

There are no nonces on front-end forms, on purpose. Nonces expire on cached pages and cause "failed" submissions. Spam protection comes from the signed timestamp, the honeypot and the CAPTCHA instead.

## Installing on a site

1. Download `spiral-forms.zip` from the latest [Release](https://github.com/kpmulligan23-creator/spiral-forms/releases).
2. Go to Plugins → Add New → Upload, then activate.
3. Go to **Spiral Forms → Settings**:
   - Paste a GitHub token so the site can get updates (see below).
   - Optional: choose Turnstile and add its site and secret keys.

### GitHub token for updates

Create a **fine-grained personal access token** at GitHub → Settings → Developer settings:
- Repository access: **only** `kpmulligan23-creator/spiral-forms`
- Permissions: **Contents: Read-only** (Metadata read-only is added automatically)

You can paste it in Settings, or keep it out of the database by adding this to `wp-config.php`:

```php
define( 'SPIRAL_FORMS_GITHUB_TOKEN', 'github_pat_...' );
```

You can use one token on every site, or a separate token per site so you can revoke one site's access on its own.

## Releasing an update

1. Change the version in `spiral-forms.php` in **both** places: the `Version:` header and `SPIRAL_FORMS_VERSION`.
2. Commit, then tag and push:
   ```bash
   git tag v0.2.0 && git push origin v0.2.0
   ```
3. The **Build release** GitHub Action checks that the versions match, lints the PHP, builds `spiral-forms.zip`, and publishes a Release.
4. Sites show the update in Dashboard → Updates within about 6 hours. Spiral Forms → Settings → "Check now" checks right away.

## Mailchimp

Add people who submit a form to a Mailchimp audience.

1. **Connect the account:** Spiral Forms → Settings → Mailchimp. Paste an API key (Mailchimp → Profile → Extras → API keys), or add `define( 'SPIRAL_FORMS_MAILCHIMP_API_KEY', '…' );` to `wp-config.php`. The settings page shows "Connected" and lists your audiences.
2. **Turn it on per form:** the form's **Mailchimp** tab. Set:
   - the **audience**, picked from your account;
   - the **email field**;
   - **other fields**: form answers into Mailchimp fields (first/last name, phone, birthday, address, custom MMERGE fields). **Auto-match** fills in the usual ones;
   - **tags**;
   - **double opt-in**;
   - optionally **only if ticked**, a consent checkbox the visitor must tick.

How it behaves:
- **Spam never reaches Mailchimp.** Only real submissions are sent, after the entry is saved and emails go out, so a Mailchimp problem never affects the visitor.
- **People who unsubscribed stay unsubscribed.** Existing members get their details updated, but their status is never changed.
- **Dates fit Mailchimp's formats.** They go into birthday fields as MM/DD, and US addresses into address fields as Mailchimp's address format.
- **Outages are retried.** If Mailchimp can't be reached, the plugin tries once more 10 minutes later.
- **Each entry shows the outcome**, for example "Subscribed · VIP list", "Pending: confirmation email sent", or Mailchimp's error.
- **The WPForms importer** converts WPForms Mailchimp add-on connections (audience, field mapping, tags, double opt-in).

## Payments (Stripe)

Two field types:

- **Payment Item:** a fixed price shown on the form, a fixed price kept hidden (still charged), or an amount the customer types (with an optional minimum). Show/hide rules work, so an item only counts when it's visible.
- **Credit Card (Stripe):** Stripe's card box (Payment Element, cards only). One per form. The charge is the total of the visible Payment Items; if that's $0 (or the card field is hidden), nothing is charged and the entry says "No payment due".

Set up in **Spiral Forms → Settings → Payments**: the client's Stripe publishable + secret keys (test and/or live), the mode, and the currency (USD, CAD, AUD, EUR, GBP). In test mode the form shows a "Test mode" note and card 4242 4242 4242 4242 works. Per form (Settings tab): the payment description shown in Stripe, and which Email field gets Stripe's receipt.

**Webhook (recommended):** in Stripe → Developers → Webhooks, add `https://SITE/wp-json/spiral-forms/v1/stripe` for `payment_intent.succeeded`, and paste the signing secret into Settings. It saves the entry if a customer closes the page during 3-D Secure.

How it works and what it protects against:

- Card details go from Stripe's iframe straight to Stripe; this site only sees a PaymentMethod id. The secret key never reaches the browser.
- The **amount is worked out on the server** from the form definition, never taken from the browser.
- All field validation and spam checks run **before** anything is charged. On a payment form, a submission flagged as spam gets an error ("your card was not charged") rather than the fake "thanks" bots normally get, so a real customer is never told they paid when they didn't.
- 3-D Secure / bank verification is handled: the submission waits (1 hour) while Stripe shows the verification, then the server re-reads the PaymentIntent from Stripe (status, amount, currency and its own token) before saving the entry and sending emails.
- **No double charges or duplicate entries:** each form visit gets an attempt ID. If the connection drops after a charge and the customer presses Submit again, the server asks Stripe what happened to that attempt (looking it up, or searching Stripe if the first request died mid-way) and returns the existing payment instead of charging again. Each payment can only be finalized once, so browser, retry and webhook can race safely, and an idempotency key covers repeated identical requests.
- Card-testing guard: 10 charge attempts per IP per hour (filter `spiral_forms_payment_attempts_per_hour`), and a form pauses payments for an hour after 25 declines (filter `spiral_forms_payment_declines_per_hour`), since the IP alone can be faked.
- The entry's Credit Card row reads like `Paid $100.00 · Visa •••• 4242 · pi_…`, and the entry screen links to the payment in the Stripe Dashboard.

Not included: subscriptions, refunds (do those in the Stripe Dashboard), coupons, quantity/multi-choice price fields, PayPal/Square.

## Moving a site off WPForms

On the site, with both plugins active:

1. **Spiral Forms → Import.** Every WPForms form is listed with its entry count, the pages it's used on, and notes on anything that can't be converted.
2. **Import form + entries.** This creates the Spiral form and copies its entries, notifications, confirmation, show/hide rules and retention setting. It also copies the WPForms CAPTCHA keys if Spiral Forms has none yet. WPForms itself isn't changed.
3. **Test** the new form on a draft page using the shortcode shown on the Import screen. Check that the notification email arrives.
4. **Swap embeds.** This replaces `[wpforms id="…"]` and the WPForms block in posts and pages, including Avada elements, with the Spiral form. A revision is saved for each page, so you can undo. Purge LiteSpeed or other page caches afterwards.
5. **Import new entries.** This picks up anything submitted to WPForms since the first import. Then deactivate WPForms.

**Payment forms:** Stripe card fields and single-item prices are converted, along with the payment description and receipt email. Imported entries keep their WPForms payment record (amount, Visa •••• 1234, the `pi_…` id with a Stripe Dashboard link). WPForms' Stripe connection can't be reused: add the client's Stripe keys in Settings → Payments **before** swapping the form in, and do a test-mode payment first.

Not converted yet (shown as notes on the Import screen): CSV email attachments, conditional notifications, multi-page forms, integrations (Constant Contact, Brevo…), invisible reCAPTCHA v2, recurring payments, payment fields other than a single item.

## Moving a site off Avada forms

**Spiral Forms → Import** also lists the site's **Avada (Fusion) forms**, with their entry counts and the pages they're used on. The process is the same as for WPForms: **Import form + entries** → test → **Swap embeds** → **Import new entries** right before retiring the Avada form.

- **Fields:** Avada's text, email, phone, textarea, number, date, select, radio, checkbox, consent and upload fields convert. A single "name" box becomes a Name field.
  - Separate **street / city / state / ZIP** boxes become **one Address field**. Old entries are recombined the same way.
- **Settings:**
  - the notification emails (including CC/BCC, with Avada `[field]` tags converted);
  - the thank-you message and submit button text;
  - placeholder-only layouts (labels hidden).
- **Mailchimp:** the audience and field map carry over, with fixes:
  - FNAME and LNAME get the first and last name, instead of the whole name in FNAME;
  - the full address goes to ADDRESS;
  - phone numbers are formatted.
- **Entries:** every submission is copied with its date, page, IP and read state. Entries whose Avada Mailchimp send was **rejected** are marked.
- **Failed Mailchimp signups:** a **"Send them to Mailchimp"** button sends the marked entries in the background (25 a minute) with the fixes above. Existing contacts keep their subscription status. It only runs when you click it.
- **Deleted Avada forms** that still have entries are imported as an archive (plain text fields).
- **Swap embeds** replaces `[fusion_form form_post_id="…"]` with the Spiral form inside an Avada Text Block, so the Avada layout stays editable. Revisions are saved.

## Developer hooks

| Hook | Type | Use |
|---|---|---|
| `spiral_forms_submission_complete` | action `( $form, $data, $entry_id, $context )` | Webhooks, CRM, Mailchimp (Phase 3) |
| `spiral_forms_validation_errors` | filter `( $errors, $form, $data )` | Custom validation |
| `spiral_forms_email_args` | filter `( $args, $notification, $form, $context )` | Change outgoing emails |
| `spiral_forms_field_types` | filter | Register field types |
| `spiral_forms_client_ip` | filter | Change how the IP is detected |

**Hide label (per field):** hides one field's label while keeping it readable by screen readers.

**Appearance (per form, Settings tab):** show labels above each field, or hide them and show the label text inside the box instead (the field's own placeholder wins if it has one; name fields show "First Name" / "Last Name"; screen readers still get the labels). Colors can be set for labels, field background, field text and placeholder, field border, button and button text. Leave a color empty to keep the default.

Styling: override the CSS variables `--sf-accent`, `--sf-border`, `--sf-error` and `--sf-radius` on `.sf-wrap`, or turn off the default styles in Settings.

## Data & uninstall

Deleting the plugin **keeps** forms and entries, so a reinstall loses nothing. To wipe all data when deleting, add `define( 'SPIRAL_FORMS_REMOVE_DATA', true );` to `wp-config.php` first.

## Roadmap

- **Next:** Avada (Fusion) forms importer, test on spiral.tech, then switch stonelawfl.com over
- **Phase 2:** better drag-and-drop builder with live preview, multi-page forms, richer show/hide rules
- **Phase 3:** webhooks, Mailchimp/email lists, others as needed (Stripe one-time payments shipped in 0.5)

**Findings so far (Nov 2026):** garylawgroup.com and stonelawfl.com use WPForms Pro for simple contact and intake forms. They use name (first/last), email, phone, address, radio, text, date, a single show/hide rule, reCAPTCHA (Stone uses v3), AJAX submit and 365-day retention. Spam is heavy: on Stone it outnumbers real entries 5 to 1. spiral.tech uses Avada forms, including a file upload.

## Layout

```
spiral-forms.php          bootstrap
includes/                 core: forms (CPT), entries (DB), renderer, submission, payments (Stripe), smart tags, spam, block, updater
admin/                    builder, forms list, entries list/export, settings
assets/                   front-end + admin CSS/JS (no build step)
blocks/form/              Gutenberg block (server-rendered)
.github/workflows/        release build
```
