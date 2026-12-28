# E-invoices (phase 1: issued by hand on Bkav)

Admin runbook for the staff invoice queue (`einvoices`, migration 2123; spec `docs/notes/billing-pricing-spec.md` §13.3). Staff work through the queue in the tab «Hóa đơn» of «Xác nhận tiền đã về» on the console: recording an invoice issued on Bkav, asking again for a failed original, withdrawing a request, correcting the buyer of an invoice not issued yet, and, on an issued one, filling in the lookup details left out, correcting once what was typed, and requesting a replacement or an adjustment. A step below that names only an Action has no screen yet.

## How an invoice moves

1. **Requested.** When staff confirm a payment (`ConfirmPayment`), the original invoice is requested in the same transaction, with the buyer's invoice details as they are at that moment. If the customer's details cannot be read into an invoice, the payment still stands, no invoice is requested, and a `buyer_details` item waits in the attention queue. Staff correct the details (`SaveBillingAccount`), then request the original (`RequestOriginalAfterAccountFix`), which also resolves the item.
2. **Asked of the issuer.** After the commit, `IssueEInvoiceJob` asks the bound issuer. Phase 1's `ManualBkavIssuer` always answers «requested», so nothing changes: the invoice waits in the staff queue (`InvoiceQueue`: every requested invoice and every failed original, oldest first). The `billing:issue-invoices` sweep (every 15 minutes) asks again for every invoice still requested (originals, replacements and adjustments), so an after-commit step that was lost never leaves an invoice behind. With phase 1's by-hand issuer the sweep asks nothing (it would only hear «requested» again); it starts asking once an API issuer is bound.
3. **Issued by hand.** Staff issue the invoice on Bkav eHoadon, check what Bkav shows, then record it (`RecordInvoiceIssued`): series (upper case, spaces dropped, no format check until ND 254/2026 is read), number, the issue time Bkav shows (at most 5 minutes ahead of now, and not before the minute the order was opened: a time outside that is usually a time-zone slip or the wrong day, and the issue time can never be changed once saved), and the lookup code and link if Bkav gave them. The customer is e-mailed the invoice after the save.
4. **Lookup details later.** A lookup code or link left out at step 3 is filled in once (`FillInvoiceLookup`). This is not a correction. The customer is e-mailed again.
5. **One correction.** A typing mistake in the series, number, lookup code or link of an issued invoice is corrected once (`CorrectIssuedInvoice`); the issue time never is. The database records the old values, who corrected them and when. A second correction is refused. The customer is e-mailed the corrected details.
6. **Buyer.** The buyer on an invoice can be put right while it is requested or failed (`CorrectInvoiceBuyer`). Once it is issued, the buyer is frozen: a wrong legal invoice is corrected by a replacement or an adjustment invoice (next section). The buyer of a replacement or an adjustment that was withdrawn, yet issued on Bkav all the same, is put right from the group «Đã rút» before its number is recorded there. If the buyer is changed while someone has «Nhập số hóa đơn» open for the invoice, their first press records nothing and shows the new buyer: compare it with the invoice on Bkav, then press again only when Bkav shows the same one.
7. **Failed.** A phase-2 API issuer may answer «failed». The invoice shows as failed, with the error code in the Audit log (`billing.invoice.failed`) and the app log. Staff ask again (`RetryInvoice`, one or a batch). The same row goes back to requested; a checkout never gets a second original.

Every typing, filling, correction, retry and request (replacements and adjustments included, with the amounts and which buyer fields changed) writes one Audit line naming the person (`billing.invoice.*`). Lines the issuer writes name `system`.

A correction or a change of buyer is saved only over what the dialog was opened on: when someone else saved the invoice meanwhile, nothing is written and the person is told to open it again.

## Replacement and adjustment invoices

A legal invoice that is wrong (buyer, amount, description) is never edited: the law corrects it by a new invoice. Staff check with the accountant which one applies, request it in the app, issue it on Bkav, then record it like any invoice (step 3, `RecordInvoiceIssued`). Both are made out to the buyer staff type when requesting (checked like the account form), or, when nothing is typed, to the buyer of the invoice they are for.

- **Replacement** (`RequestReplacement`): bills the order's totals again and stands in for an issued original or replacement of the same order. One per invoice: a second is refused («already has a replacement») unless the first one failed. Refused once the invoice has an adjustment requested or issued: an adjusted invoice is put right by another adjustment. Staff may say why in a note of up to 500 characters, kept in the Audit line.
- **Adjustment** (`RequestAdjustment`): signed amounts before tax and of tax (a reduction is negative), of an issued original or replacement that has not been replaced. Both amounts 0 means an adjustment of information only (the buyer's name, tax code or address, a description, or the buyer put back to an earlier one), and needs a note saying what it puts right («nội dung cần sửa», up to 500 characters); any adjustment may carry one. The note is kept in the Audit line `billing.invoice.adjustment_requested`, not on the invoice row: type the same text on Bkav. The amounts are refused when they cannot be right: the amount before tax and the tax moving opposite ways (a reduction with an increase of tax); tax on an order that is exempt, outside VAT or taxed at 0 %; and no tax on an amount that the order's rate taxes (0 tax is allowed only where the rate gives 0). An adjustment identical (same amounts and buyer) to one of the order still waiting is refused as a second click, whatever its note says: issue or withdraw the waiting one first. An order whose lines carry more than one tax rate cannot have its amounts adjusted here, only its information: the table keeps one amount before tax and one of tax, not the rate they belong to. Ask the accountant and handle it outside the app.
- **Never below zero.** The adjustments of an order never take its invoiced amount, before tax or of tax, below zero. When one is requested, every adjustment requested or issued counts; a request past that is refused.
- **One at a time, in the order requested.** An adjustment is issued only once every earlier adjustment of the same order is issued (a failed one no longer counts), and only while the order's amount plus the adjustments issued plus this one stays at zero or above. Otherwise the queue shows it as «đang chờ» with the reason («an earlier adjustment is not issued yet» or «would go below zero»), the issuer is not asked, and recording it is refused with the same reason. Example: an order of 100 000 ₫ with +50 000 ₫ and then −120 000 ₫ requested. Issue the +50 000 ₫ first; the −120 000 ₫ waits until then. Once an adjustment is recorded (or an API issuer answers it), the order's next one is asked for.
- The issue time of a replacement or an adjustment is never before that of the invoice it is for.

A failed replacement or adjustment is not asked again (`RetryInvoice` is for originals): request a new one.

### When to withdraw a request

Staff withdraw a replacement or an adjustment still waiting (`WithdrawInvoiceRequest`, with a reason of up to 500 characters) when it will never be issued:

- it was a mistake: the wrong invoice, the wrong amounts, a replacement where an adjustment was meant;
- a reduction waits «would go below zero» and nothing before it can be issued any more: the increase it counted on failed or was withdrawn. It stays stuck until withdrawn. Withdraw it, then request it again once an increase that covers it has been issued, or with amounts the order can bear;
- an adjustment waits «an earlier adjustment is not issued yet» behind one that was a mistake: withdraw the earlier one.

Before withdrawing, check on Bkav that the invoice was not issued there. If it was, record it instead (step 3). If a withdrawn request turns out to have been issued on Bkav after all, record it anyway: the app accepts a withdrawn replacement or adjustment, so it shows the legal invoice Bkav holds. Staff whose dialog «Nhập số hóa đơn» was open while someone else withdrew it are told so once, and record it with a second press. Later, it is in «Đã rút» (tab «Hóa đơn»), with who withdrew it, when and why: press «Nhập số hóa đơn» there and enter what Bkav shows. The same checks apply as to one still waiting: an adjustment is recorded only in its turn and while the order's invoiced amount stays at zero or above, and a replacement or adjustment only while no other replacement or adjustment of the same invoice stands in its way. If the app refuses it for one of these, ask the accountant how to put the legal invoices right before doing anything else.

A withdrawn request is marked failed and leaves the queue, «Đã rút» lists it, and the Audit line `billing.invoice.withdrawn` names the person and the reason. It counts for nothing and blocks nothing: the order's next waiting adjustment is asked for at once, and a withdrawn replacement no longer stands in the way of another replacement or of an adjustment. An original is never withdrawn (an order keeps its one original), nor an invoice already issued or failed. If two staff withdraw the same request at once, one succeeds and the other is told it can no longer be withdrawn.

## Order of the steps: confirm the payment, then issue on Bkav

The normal order is: confirm the payment in the app (`ConfirmPayment`), which requests the invoice, then issue it on Bkav and record it (step 3).

If staff issued on Bkav first, before confirming the payment in the app: confirm the payment, then record the invoice with the real issue time Bkav shows. The app accepts it. The issue time only has to be no earlier than the minute the order was opened, not the minute the payment was confirmed, so a real time is never refused because the confirmation came later. Never type a later time to get past a refusal: the issue time is frozen once saved.

## Before switching from the by-hand issuer to an API issuer

The by-hand issuer (`ManualBkavIssuer`) leaves every invoice `requested` until staff record it. Once an API issuer is bound, the first `billing:issue-invoices` sweep asks the issuer to issue every invoice still `requested`: originals, replacements and adjustments. One that staff already issued by hand on Bkav but never recorded in the app would be issued a second time: a second legal invoice.

Before the switch:

1. Record (step 3) every invoice already issued by hand on Bkav, replacements and adjustments included.
2. List every `requested` invoice (the tab «Hóa đơn», which lists the failed originals with them, or on the database `select e.ulid, e.kind, c.code, e.created_at from einvoices e join billing_checkouts c on c.id = e.checkout_id where e.status = 'requested' order by e.created_at, e.id`) and look up each order code on Bkav. Every one left must be an invoice not yet issued on Bkav. None may be an invoice issued outside the app.
3. Change the code for the buyer, which today relies on the by-hand issuer. The console requests a replacement or an adjustment with the buyer of the invoice it is for, and staff correct that buyer on the request afterwards; an API issuer would issue it before they can. The two dialogs must send the buyer with the request (`RequestReplacement` and `RequestAdjustment` already take one), and `IssueEInvoiceJob` must compare the buyer it sent with the one on the locked row (`InvoiceSeen::buyer`) before it writes the answer.
4. Only then bind the API issuer.

## Two invoices typed with each other's numbers

Example: invoice A was really issued on Bkav as number 101 and invoice B as 102, but staff typed 102 on A and 101 on B. The correction cannot swap them. The (provider, series, number) key is checked row by row, so typing 101 on A while B still holds it is refused («this series and number are already recorded on another invoice»). Typing a stop-gap number first would use up A's only correction.

What to do:

1. Do not correct either row in the app. Write down both invoices' ulids, order codes, and the numbers Bkav really shows for each.
2. Check on Bkav which buyer and amount each real number carries. If the legal invoices themselves are right and only our rows are swapped, the customers' legal documents are correct. What is wrong is our record and the e-mails sent.
3. Ask the technical team for a one-off fix, reviewed like a migration and run only with the owner's OK for that release. The app cannot do it: the guard allows one correction per row and records it, and the key is not deferrable, so the swap needs a temporary number and more than one write per row. The one-off writes both rows in one transaction, keeps what each row held before (as `corrected_from` does), and writes an Audit line naming who asked.
4. E-mail both customers the right details (the technical team can re-send the invoice mail after the fix).
5. If a legal invoice on Bkav carries the wrong buyer or amount, that is not a typing mistake. Request a replacement or an adjustment invoice (section «Replacement and adjustment invoices»), issue it on Bkav and record it.

## Checks

- Invoices waiting: the tab «Hóa đơn», or on the database `select status, count(*) from einvoices where status = 'requested' or (status = 'failed' and kind = 'original') group by status`.
- Paid orders with no original and no open `buyer_details` item should be 0: `select c.code from billing_checkouts c where c.status = 'paid' and not exists (select 1 from einvoices e where e.checkout_id = c.id and e.kind = 'original') and not exists (select 1 from billing_attention_items i where i.checkout_id = c.id and i.kind = 'buyer_details' and i.resolved_at is null)`.
- The sweep runs: `php artisan schedule:list` in the scheduler container lists `billing:issue-invoices`.

## The seller on payment requests

`php artisan billing:seller --name=… --tax-code=… --address=…` sets the company printed as the seller on a customer's payment request («Đề nghị thanh toán», on the order page of a new website). Give all three as registered; the command prints them back and asks before it saves (`--yes` answers for a script), and each change has its Audit line (`billing.seller.set`). With no option it shows the one set, or says that none is, or that the stored one cannot be read (setting it again replaces it). While no seller is set or it cannot be read, or no account receives transfers (`billing:transfer-account`), customers are offered no payment request; ordering and paying go on as before. The payment request does not stand in for a VAT invoice. Its buyer is the customer's invoice details as they are when it is opened, what the invoice would copy if the payment came then (an order stores no buyer until it is paid); without details, or with ones that cannot be read, it is printed with no buyer.
