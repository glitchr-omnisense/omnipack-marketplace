# Changelog

## [Unreleased]

### Fixed

- **An order collected at the shop is invoiced to the name given with its hand-over** (`Pickup::getContactName()`). It has
  no address, and an account without a name of its own had its username or its e-mail address printed as the buyer. An
  account with a first and a last name, a company and an address are read first, as before.
- **The invoice's PDF opens when its seller or its buyer lacks an optional field** (an e-mail, a legal form, a SIREN...): a
  seller the application gives itself, an invoice kept from before a field existed. Where Twig is strict (`kernel.debug`),
  it was an error 500.

## [4.1.0]

### Before updating

No schema change, and no key of the texts or of the configuration is gone. `public/css/marketplace.css` changed: run
`assets:install`. What a shop will see change:

- **No invoice without its seller.** Issuing one is refused while `marketplace.invoice.seller`, or the store, names no
  name, no address, no city (the few countries without one apart), or no VAT number where VAT is charged, and while a
  value is a blank left for later (`[VAT number to supply]`). With `auto_issue` a paid order then has no invoice until
  they are supplied, and none is issued by itself afterwards: the back office's orders and invoices name those waiting,
  each is issued from its page. To check first: the seller's block, and the VAT number of each store.
- **Prices are typed as they are read** - 19,90, no longer 1990 - on the back office's screens of the products, the
  options, the shipping methods and the quotes' lines, and on every screen that inherits their fields without declaring
  its own (omnipack/restaurant's dishes and menus, omnipack/classroom's resources, omnipack/forge's licences and hour
  packs, an application's own). What is stored has not changed. Tell who types them: 1990 is now 1,990.00. A negative
  price is refused, an option's apart.
- **The delivery's charge is VAT included on every page**, as invoices already counted it. The totals paid are the same;
  the total before VAT and the VAT of an order with a delivery are not, on its pages and in its mail. A shop that typed
  its charges before VAT charges that much too little: it types them again, VAT included.
- **An accepted or paid quote is locked**: neither edited nor deleted. "Withdraw the quote" cancels its waiting order with
  it. A quote's status is chosen in a list, without "Accepted" and "Paid": the client's answer and the money set them. A
  quote put to either by hand is taken up by "Withdraw the quote", as long as no money came for it.
- **A method that delivers in 0 days**, without a carrier nor a tracking URL, is a pickup: its orders are marked done, not
  shipped. A letter, or the shop's own round, takes one day at least.
- **Among several stores, an owner sees theirs only**: orders, quotes, invoices, payments, parcels and the list to ship.
  Nothing changes for who owns all of them or none, nor where the application sets its own `setEntityPermission()`.
- **The quotes' words** fit any trade ("devis", "prix unitaire", "départ usine") in place of a wine merchant's; the files
  are named `devis-<reference>.pdf`. The former words are written back in the application's own translations (below).
- **An invoice's discounted line** prints the price agreed for one and the discount, also when an invoice already issued
  is printed again. Its amounts have not changed.
- **A template of the application's own hides what changed in the bundle's.** To compare, where one stands in for it:
  `client/_totals`, `client/_vat`, `client/cart`, `client/checkout` (whom to invoice for a quote's order, the total of
  each delivery), `client/order`, `client/quote/index` and `show` (giving up an accepted quote), `quote/quote.pdf`,
  `invoice/invoice.pdf`, `email/order_confirmation`, `email/quote_sent`, `admin/shipping_queue` (its forms: a parcel
  without a number, a pickup).
- **A member who changes their e-mail address** must lose their confirmation (`verify(false)`) in an application that lets
  them: quotes are given to the account that confirmed the address they were sent to.

### Changed

- `Controller\Client\PaymentController` takes its event dispatcher as
  `Symfony\Contracts\EventDispatcher\EventDispatcherInterface` in place of
  `Symfony\Component\EventDispatcher\EventDispatcherInterface`, whose autowiring alias Symfony 8.2 deprecates: the
  same `event_dispatcher` service on every Symfony line, without the deprecation. It only dispatches.
- `symfony/browser-kit` in `require-dev`. Symfony 8.2 keeps the mailer's message logger, which the Mailer assertions
  (`getMailerMessages()`) read, only beside the profiler or the test client, and the test client only with
  BrowserKit: a kernel booted in this checkout (`Base\Testing\PackageKernel`, `framework.test` on) keeps them.
- The default texts of the quotes fit any trade: in French "devis" in place of "cotation", "départ usine" of "départ
  chai", a quantity and a unit price in place of lots (also in English and Japanese), without a wine merchant's
  examples in the request form; a line sold by several prints what its price is for ("18,00 € / 12"). The files are
  named `devis-<reference>.pdf` and `devis-signe-<reference>.pdf`. No key is gone: a site that wants the former words
  writes them in its own `translations/marketplace+intl-icu.fr.yaml` (`quote.*`, `product.lot`, `product.quote`,
  `cart.error.minimum`, `shipping.error.out_of_zone`). The addresses `/cotation` (`marketplace.quotes.path`) and
  `/mes-cotations` have not changed.

### Fixed

- The name written above the street in a quote's delivery address is not its street. "Atelier Durand / 12 rue des
  Tonneliers / 67000 Strasbourg" gave an order, and an invoice, to "Atelier Durand, Atelier Durand, 12 rue des
  Tonneliers". The name the address already bears is left out; the contact's, for a company, completes the address.
- The checkout's total left the delivery out, or gave the one of a payment that had not gone through, and the button to
  pay came right under it. The total shown is now that of the delivery ticked, right above the button, without a
  script: the order's own computation, what it is charged and invoiced. The delivery ticked is the order's while it is
  offered, else the first: none was ticked where the shop no longer offered it.
- "Accepted" and "Paid" are no longer in the list of a quote's status: chosen by hand they closed the quote without an
  order, or without its money. One put to "Paid" so while its order waited for its payment had no way back: "Withdraw the
  quote" cancels that order with it, and the quote may be taken up again - never when money came.
- The hours of the back office's quotes, invoices, payments, list to ship and invoice's life were UTC's, an hour or two
  behind a shop in France and the day before around midnight. They are shown in the zone omnipack/admin shows the others
  in: the visitor's, or the application's (`date.timezone`) when it is not known. Nothing stored has changed.
- On the list to ship, the buttons no longer cover the articles at 1280 px: they are on a line of their own, under
  columns that wrap. An order collected at the shop is no longer offered "Mark as shipped", only to be marked done: its
  hand-over says so, or its method, without a carrier nor a tracking URL, which delivers in 0 days.
- The request, the delivery address and the message of a quote were cut at 64 characters, on one line, on its page in the
  back office. They are whole there, line by line.
- A quote's line says that its label and its price, left empty, are filled from the product when the quote is saved: in
  the two fields, and in the help of the product. Choosing one seemed to do nothing.
- A quote line, or an option of a product, refused in the back office came back folded: nothing seemed to happen, the
  message being inside. The form refused comes back with them unfolded.
- On a phone the basket's table went past the screen, and widened the page of a host laid out as a grid: its columns
  fit, and what does not scrolls in the table. The order's page in the back office no longer overflows for a line sold
  with a discount.
- In Japanese, the invoices (their pages, mails, states and the back office's messages), the quick order, the consents
  asked before paying, the quote's PDF and the names of a third of the records were missing, and read in English.
- The words a buyer typed for a line (an engraving) lost their line breaks on the order's page in the back office.
- A quantity above the stock, or above what one order holds, was brought down in the basket without a word: its buyer
  is told the quantity kept, and why.
- The list to ship says when it is cut (the 200 latest orders, of how many), and shows the billing address, said to be
  that, where the order names no place to deliver: a quote's order read a name and a country there.
- A quote's free line bears no VAT when the shop's rates are only on its products, and nothing said so before the
  invoice. The quote's page and form give each line's rate, and name the lines without VAT of a store that charges it.
- The invoice printed a discounted line at a unit price nobody had been told (270.00 for a price of 300.00 less 10 %).
  It prints the price agreed for one, and the discount under the line's label. The amounts have not changed, nor has the
  Factur-X; an invoice already issued is printed so too.
- A negative price (a product's, a delivery's, a quote line's) is refused on its field; an option may still take
  something off. In a currency without cents "1,200", "1.200" and "1200.00" are read, and the example of the message is
  in the currency and the language of the field. In Arabic and in Persian the field refused the amount it had printed
  itself.
- A quote line whose price was left empty, or negative, was kept at 0 without a word. Beside a product of the
  catalogue, an empty price and an empty label are now the product's; on a free line the price is asked for, 0 being
  typed when it is given away.
- A quote whose mail could not leave was marked sent all the same, on an error page. The mail goes first; when it fails
  the quote stays as it was and the seller reads why.
- An account whose address is not confirmed was told "No quotation yet" while one waited for it. The page of its quotes
  says to confirm the address, and the link of the confirmation's mail leads back to the quote, not to the profile.
- The seller's identity asked of an invoice refuses blanks, not names: "Todo Vino SL", "Rua Todo o Mundo 3" or
  "Studio [plan B]" were taken for texts left to complete. A seller in Singapore, Monaco, Hong Kong, Macao, Gibraltar
  or the Vatican needs no city. Where no VAT is charged, words in place of the VAT number ("TVA non applicable, art.
  293 B du CGI", "N/A") no longer refuse the invoice: they are not written as a number, and become a mention where the
  invoice states no exemption.
- An invoice that should have issued itself (`auto_issue`) and was refused for want of the seller's identity was said
  in the log only: the back office's orders and invoices name the orders waiting and what to supply, and the order's
  page says why it has no invoice.
- Where there are several stores, the owner of one could issue the invoices of another's orders, credit them, send its
  quotes, mark its parcels, and read its buyers' addresses. The orders, quotes, invoices, payments and parcels listed,
  opened and acted on are now those of the owner's stores, and a quote is not given to somebody else's. Nothing
  changes for the creators, for who owns every store or none (staff let in by the application), nor on a screen whose
  permission the application chose (`setEntityPermission()`).
- An accepted quote no longer changes under its order: the seller could still edit its lines, prices, discount and
  status, the client paying the order made of the former ones. Its form no longer opens, it is not deleted, and
  "Withdraw the quote", on its row and its sheet, cancels its waiting order and payments with it - never a paid one,
  nor one whose invoice stands. Its client gives it up from its page, where its basket stayed for ever; the shop is
  told by mail.
- `Checkout::cancel()`: an order cancelled stays cancelled when a payment page left open expires; it went back to being
  a cart.
- The delivery's charge is what the customer pays, VAT included, on every page as on the invoice. The basket, the
  checkout, the order's page, the back office and the confirmation counted it in the total before VAT (374.90 where
  the invoice says 372.42) and left its VAT out. The total paid has not changed. The charge is followed by "incl.
  VAT" when the order bears VAT, the back office says so where it is typed ("Price incl. VAT"), the basket shows it
  once chosen, and the confirmation lists it with the total before VAT, the VAT and the total.
- The delivery address of a quote is read from its last line up. A street number of four or five digits ("1250 chemin
  des Vignes") was taken for the postcode, and the town's line for the street, on the order and in the list to ship.
  Every line typed is kept (the first is the street, the others complete it), and "12 rue des Tonneliers, 67000
  Strasbourg" is read on one line too.
- "Send" on a quote's form sent the quote as it was last saved: the prices just typed were lost, and the client got an
  offer at the former ones. The form's button is now "Save and send" (`submit_action=saveAndSend`), what is typed
  saved, then sent. A quote already accepted, paid or declined is no longer sent again, and one sent again after its
  date has a new one (`marketplace.quotes.validity`): its client could not have accepted it.
- `Checkout::cancel()`: an order placed with a transfer or to pay at the counter, after a card page left open, stays
  placed when that page expires a day later. It went back to being a cart, which the customer's next purchase reused.
- An order paid by transfer went on telling its buyer, on its page, the account to pay to once the money had come: they
  could pay twice. The instructions of a payment are shown while it is waited for.
- The confirmation of an order writes its dates as its reader's language does ("26 décembre 2026"), not "2026-12-26".
- A line added to a quote starts with one unit, sold by one: its two fields came empty and required, and the form could
  not be saved before they were filled.
- The e-mail of a quote gives its date as the seller typed it (rendered by a worker in another time zone, it was the
  day before), and says nothing of the terms where the quote has none ("conditions —"). This e-mail, the request's,
  the invoice's and the order's confirmation are written in the language of their subject, not in the worker's: an
  amount read "€ 1550.45" in a French one.
- The quotes by status (`/admin/marketplace/quotes`) open the application's own quote screen where it extends this
  bundle's: the page answered 500, `QuoteCrudController` being no longer the one registered.
- `OrderReferenceTest::testATakenReferenceIsDrawnAgain()` seeds the generator anew on each attempt
  (`20261020 + $attempt`, five different references within a second). An attempt that crossed a second left an
  order drawn in the next one, whose reference the next attempt, seeded alike, set again by reflection: its flush
  failed on the unique column, now and then.
- `MarketplaceVoter`: the owner of a store was refused (403) the edition of its quotes, listed in front of them. A
  record's store is now known for a quote (its own, its first product's, else `marketplace.quotes.store`: where its
  order is made), an order and what hangs on it (invoices, payments, shipments, pickups, subscriptions, lines) and a
  product's options. A discount or a fee without a scope, a quote no store is known of, hold in every store: who owns
  them all may change them - on a site with one shop, its owner, locked out of them once saved.
- `Checkout`: an order made from an accepted quote is paid whatever its products' availability - one sold in store
  only was refused at the payment, its client left with a quote accepted and nothing to pay.
- The order of an accepted quote is the quote's money, to the cent. A free line (a transport, a fitting: a product of
  no store) sold at 0 % of VAT in the order, on its page and on the invoice: it sells at the rate of its order's
  store (`Pricing::vatRateFor()`). The quote's discount is shared between the lines as their discount, in place of
  unit prices rounded one by one, whose total was another than the quote's by some cents. The shop's running
  promotions and coupons no longer cut the prices of a quote.
- The basket of an accepted quote is paid as it is, or left there: its quantities could be changed and its lines
  removed one by one, each keeping the price agreed for the whole, a coupon applied to it, and a product added in the
  shop went into it. `Cart::update()`, `Cart::remove()` and `Pricing::applyCoupon()` refuse it (`cart.error.quoted`),
  `Cart::of()` no longer finds it (a cart of its own is opened beside it), and its page shows neither quantity,
  removal nor code. A line whose product is in no store no longer links to a page that does not exist.
- A quote sent to an e-mail address belongs to the account that has confirmed this address
  (`Base\Entity\User::isVerified()`): an account opened with somebody else's address, never confirmed, listed,
  accepted and declined their quotes (`QuoteRepositoryTrait::findForClient()`, `Client\QuoteController`). The private
  link of the e-mail opens the quote as before; signed in with the address not confirmed yet, or with another one,
  its page says so in place of buttons that would be refused. A client set on the quote is unchanged.
- The order of a quote is paid with an invoicing address. Its only address was read in the client's words, without a
  postcode, and its invoice printed none: the checkout of a quoted order asks whom to invoice (`billing[...]`, kept as
  the order's `BillingAddress`), with what the quote or the client's last order says already written in; given back
  with what was typed when a part is missing. A site whose own `checkout.html.twig` has no such fields sells as
  before. The postcode and the city typed on a quote are read as such; a quote without an address no longer prints
  "-" as one. The invoice names the company of the quote (SIRET, VAT number) where the customer's account names none,
  and prints the address' complement, which it left out.
- "Issue the invoice" and `marketplace.invoice.auto_issue` go by the money received (`Order::getPaidAt()`), no longer
  by `Order::isPaid()`, true of any order placed: a transfer that never came had its invoice, saying it was paid. An
  order still waiting for its money is invoiced by an action of its own, "Invoice before payment"
  (`Controller\Admin\Order\IssueInvoiceBeforePayment`, which asks first): the invoice says all that is due, and is
  marked paid when the money comes, with or without omnisense/omnibill.
- The orders to ship: a parcel's number is asked for where the shipping
  method names a carrier or a tracking URL, and nowhere else. An order
  collected at the shop, a letter, the paid order of a quote (a fitting, which
  has no method) is marked done from the list and leaves it; before, the last
  one waited there for ever. The list reads the paid orders themselves, no
  longer the last 200 of the shop, carts included.
- The screens where a product is chosen - a quote with a line of the catalogue,
  a group of options - open on a site that has no
  `entity/marketplace/product.html.twig` of its own: the list names the product.
  They were an error page (500), the quote's edit form among them. The same for
  a review (`Product::__autocomplete()`, `Review::__autocomplete()`).
- The back office's amounts are typed and read as money - 19,90 -, no longer in
  cents: a product's price and starting price, a shipping method's, a quote's
  line, an option's extra; the transactions and the quotes' totals are printed
  in their currency. What is stored has not changed (1990), a currency without
  cents or a made-up one is typed in units, and more decimals than the currency
  has are refused on the field. A screen of your own that extends one of them
  and declares its own field keeps typing what it typed; the old labels
  ("(cents)") are still there for it.
- A payment method's refund fee is chosen among the shop's fees: it was asked as
  a number, which the form could not take.
- An order's page in the back office shows what was ordered - its lines, quantities and amounts, the discount, the
  shipping, the VAT -, the invoicing and delivery addresses, the parcels, and where its money stands: received and
  when, or awaited and how much, each payment below. Its invoices are links to their documents. It printed
  "ORDER_CONFIRM", a number of payments, and no line at all. The orders' list has a column for the total; a quote's
  page lists its lines and its total.
- The states of an invoice and of a payment, the notes of the payment and shipping methods, the price rules of a
  shipping method ("one price per order", "one price per item shipped") read in the reader's language in the back
  office, in place of constants and of English sentences.
- The orders to ship can be read and filled in on a phone: an address was cut at its first line.
- A product's form has its pictures: those it has, each with a box to take it away, and a file input for more (the
  first one is the product's in the shop). No screen offered them. The shop's pages print the address the site's image
  service gives a stored picture; they printed its path on the server, which no browser could open. A product's page
  names its availability in words.
- An invoice is no longer issued with a seller visibly missing, frozen on it for good: no name or address, no VAT
  number where one is required, a value that is not a VAT number, or a blank left for later (`[VAT number to supply]`).
  `Invoices::issue()`, `issueFor()` and `reissue()` - before its credit note - refuse it and say what to supply and
  where; no number is taken. A seller under the franchise needs no VAT number. **To check before updating**: a site
  whose `marketplace.invoice.seller` has no address, or whose stores charge VAT without a number, issues no invoice
  until they are supplied.
- The payment and delivery choices of the checkout stay in their column on a site whose stylesheet sets no
  `box-sizing`: they went past the edge of a phone's screen.

## [4.0.1]

- The release of 4.0.0: WithoutDoctrineTest expects the invoices' flows' table only where omnisense/omnibill is
  installed, as the bundle maps it.

## [4.0.0]

Doctrine is the site's choice: the bundle requires no Doctrine package and runs on omnibridge/eloquent as on
omnibridge/doctrine (omnisense/omnibase 7.2, omnibridge/symfony 3.2).

### Changed

- The back office's actions are pages of their own (omnipack/admin 2.2's `#[CrudAction]`, required): the invoices'
  `Controller\Admin\Invoice\Send`, `Refresh`, `MarkPaid`, `Reissue`, `Credit`, `ConfirmDeposit`, `ConfirmStatus`
  (their `attempt()` in `AbstractInvoiceAction`), `ExchangeRate\RefreshRates`, `Order\IssueInvoice`, `Quote\Send`,
  `EReport\Collect` and `EReport\Send` (with omnisense/omnibill only, as their screen). The CRUD controllers keep the
  screens and their buttons, and lose the services only an action used (`InvoiceCrudController::setInvoiceServices()`,
  `OrderCrudController::setInvoiceServices()` and `QuoteCrudController::setQuoteServices()` take fewer arguments,
  `EReportCrudController::setReportingServices()` is gone). Routes, addresses, tokens and permissions unchanged.
- `doctrine/orm`, `doctrine/doctrine-bundle` and `symfony/doctrine-bridge` leave `require` (they stay in
  `require-dev` for the Doctrine half of the suite). A site on Doctrine requires them itself, with
  `omnibridge/doctrine`; one on Eloquent requires `omnibridge/eloquent`. `doctrine/collections` (the entities'
  collections, no ORM) is required; `omnisense/omnibase` `^7.2`, `omnibridge/symfony` `^3.2`.
- The entities and their enum column types are found where they are (omnisense/omnibase 7.2's discovery: `src/Entity`,
  `src/Enum`), on either persistence: the prepended `doctrine.dbal.types` and `MarketplaceExtension::ENUMS` are gone.
  The invoices' transmissions (`src/Invoice/Transmission/Entity`, with omnisense/omnibill) are declared through
  `base.entity_folders` in place of a Doctrine mapping of their own (its alias `MarketplaceInvoiceTransmission` with it).
- The back office's quote lines, product associations and attribute set fields choose their product or adapter with
  omnibase's `SelectType` in place of Symfony's `EntityType`.
- Tested without Doctrine: `tests/Kernel/WithoutDoctrineTest` boots the bundle on `Base\Testing\PackageKernel`, Doctrine's
  namespaces absent, makes the schema with `omnibridge:schema:create` and writes and reads a store.

## [3.0.0]

The bundle presumes no provider: its providers, engines and persistence bridge are suggested, switched on when
they are installed; its family core, omnisense/omnistate, stays required.

### Changed

- `omnistate/annuaire-entreprises`, `omnistate/vies`, `dompdf/dompdf`, `horstoeko/zugferd` and
  `omnibridge/doctrine` move from `require` to `suggest` (and `require-dev`). A site that uses them requires them
  itself: `composer require omnibridge/doctrine dompdf/dompdf horstoeko/zugferd omnistate/annuaire-entreprises
  omnistate/vies`.
- Without dompdf/dompdf an invoice is its page: `/factures/{number}` answers the HTML the PDF prints, and
  `Invoices::send()` mails its signed link without an attachment (`Invoices::hasPdf()`; the e-mail's text says so,
  `invoice.mail.linked_text`). Without horstoeko/zugferd the PDF carries no Factur-X; `FacturX::xml()` and
  `validate()` throw a `LogicException` saying what to install.
- Without a register's provider a company or a VAT number is `UNAVAILABLE` (`CompanyRegistry`, `VatNumbers`), as
  when the register does not answer.
- The source names no Doctrine class: `#[OrderReference]` draws on the neutral flush (`onOnFlush()`, the
  insertions read from `Base\Contract\Schedule`), and an issued invoice is guarded by a neutral lifecycle listener
  (`EntitySubscriber\IssuedInvoices`) in place of a Doctrine lifecycle callback: the same on every persistence.
  `OrderReference::unique()` takes the unit of work (`Base\Contract\UnitOfWork`) in place of Doctrine's
  `OnFlushEventArgs`; `Invoice::refuseChanges()` takes the fields changed in place of `PreUpdateEventArgs`.

### Fixed

- `FacturX::PROFILE` named horstoeko/zugferd's class: making the invoices' service failed where that package was
  not installed, although it was meant to be optional. It is the profile's value (2, EN 16931).

## [2.0.1]

- omnibridge/doctrine `^3.0|^4.0`. `Order::getArrivingTime()` adds the delivery delay to the moment it returns: with
  omnibridge/doctrine 4.0 `paidAt` is read as a `\DateTimeImmutable`, whose `modify()` left the copy unchanged (the
  estimate was the payment's moment); its PHPDoc says `\DateTimeInterface`.

## [2.0.0]

omnibase/marketplace 2.0.0: the shop of omnibase sites (catalogue, cart, checkout, orders, quotes, invoices,
entitlements, wishlists) on the agnostic persistence. Its repositories extend
`Base\Database\Repository\ServiceEntityRepository` and query in omnibase's finder language, the bulk updates
(`updateBy()`), the rows read for update (`lockOneBy()`) and the LIKE on a JSON field included, each query written once
and compiled by the engine of the persistence chosen (omnibridge/doctrine or omnibridge/eloquent); its services write
through `Base\Contract\UnitOfWork` and lock rows through `RowLocks`. The code names `Base\` and its own
`Base\Marketplace\` only. Requires omnisense/omnibase `^7.0` and the omnibridge bridges at
their new majors (omnibridge/symfony and omnibridge/doctrine `^3.0`, omnibridge/eloquent `^2.0`).

## [1.1.2] - 2026-11-14

### Changed

- Accepts omnisense/omnibase 6.0, omnibridge/symfony 2.0 and omnibridge/doctrine 2.0 beside 5.1, 1.1 and 1.0
  (`^5.1 || ^6.0`, `^1.1 || ^2.0`, `^1.0 || ^2.0`). The same code runs on both lines.

### Fixed

- `Product::__autocomplete()` and `Review::__autocomplete()` fell back on BaseTrait's `getTwig()`, which
  omnisense/omnibase 6.0 removes, when no omnibridge Views is registered: they answer the entity's name then. Under
  Symfony (TwigViews) nothing changes.
- `QuoteSignaturesTest` gives `Base\Service\Signatures` a unit of work (`UnitOfWorks::of()`), not the entity manager,
  which 6.0 no longer takes.

## [1.1.1] - 2026-11-14

### Fixed

- The statements were shown, recorded and e-mailed in English on a site in another language: `Consents` took the
  translator's language only from a translator implementing `LocaleAwareInterface`, which omnisense/omnibase's
  `Base\Service\Translator` does not, and fell back on a fixed `'en'`. The language is now the one asked, else the
  current request's, else the translator's (any translator that says it), else `kernel.default_locale`
  (`Consents::locale()`). Each statement's `locale` is the language its text was actually found in (the catalogues'
  fallbacks followed), so a record's `locale` is always the language of its `text`.
- `Consents` takes two optional trailing arguments, `RequestStack` and `kernel.default_locale` (autowired).
- `CheckoutConsentTest`: a French page shows, records (text, hash, `fr`) and confirms the French texts; each
  statement says the language its text is in (`fr_FR` is `fr`, an unknown language its fallback). docs/withdrawal.md,
  "The texts".

## [1.1.0] - 2026-11-14

### Added

- What a buyer states before paying, recorded and confirmed (docs/withdrawal.md). An engineering mechanism prepared
  for a lawyer's review, its assumptions listed there. Backward compatible: nothing is asked until the host names
  its terms or marks a product.
  - `marketplace.consent`: `terms_route` (+ `terms_route_parameters`), `terms_version`, `businesses` (`ask` |
    `skip`), `confirmation_email`.
  - `Enum\Withdrawal` (`none`, `digital_content`, `service`) and `Product::getWithdrawal()` / `setWithdrawal()`,
    kept in a new nullable column `withdrawal`; a variant is as its principal, a product class says its own by
    `defaultWithdrawal()`.
  - The checkout (`Form\CheckoutConsentType`, inside its form): the terms of sale's box whenever `terms_route` is
    set, the immediate supply's box for digital content (Code de la consommation L221-28 13°), the early start's
    for a service (L221-25, L221-28 1°); unticked, each one required, the version of the texts shown checked. A box
    missing or texts changed: the page again, 422, nothing paid.
  - `Entity\Order\Consent` (table `marketplace_order_consent`): each statement word for word, its SHA-256, its
    language, the terms' link and version, the channel (`checkout`, `hub`), when. No IP address, no user agent.
  - `Service\Consents`: the statements an order asks (`statementsFor()`), their version, `record()`, `of()` - what
    omnibase/forge's one-click purchases use as well.
  - `EventListener\OrderConfirmationListener`: an order paid that carries statements is confirmed to its buyer by
    e-mail (`@Marketplace/email/order_confirmation.html.twig`, the durable medium of L221-13);
    `@Marketplace/email/_consents.html.twig` for a host's own e-mail.
  - The texts in `@marketplace.consent.*`, fr and en.
  - `CheckoutConsentTest`.

### Changed

- A quick order refuses a product marked `digital_content` or `service` (`quick.error.statements`): it asks no
  statement; the basket does.
- The bundle's classes extend omnibridge/symfony's `AbstractBaseBundle`, `AbstractBaseExtension` and
  `AbstractBaseConfiguration` by their names (`Omnibridge\Symfony\Omnibase\Bundle\*`), no longer by the former
  `Base\Bundle\*` ones, which omnisense/omnibase keeps only as aliases until 6.0. The same classes: nothing changes
  for an application. The example application registers `Omnibridge\Symfony\Omnibase\BaseBundle` (`Base\BaseBundle`
  is its former name).
- `OrderCrudController`'s "cart" filter says its condition with `Filter::matchWith()` only: its `applyWith()`
  (Doctrine's QueryBuilder, deprecated by omnibase/admin since its step B1b) is gone. With omnisense/omnibase 5.1 and
  `OrderRepository`, which reads the finder, the admin builds the orders' list through the finder and never called
  it. Only an application's controller extending `OrderCrudController` and overriding one of the admin's deprecated
  QueryBuilder hooks (`createIndexQueryBuilder()`, `applySearch()`, `applyFilters()`) had the filter written on the
  QueryBuilder; it moves to `indexCriteria()`. `OrderCartFilterTest` drops its QueryBuilder case.

### Schema

- New table `marketplace_order_consent`, new nullable column `withdrawal` on the products' table: the host's
  migration (`make:migration`).

## [1.0.0] - 2026-11-13

### Changed

- Installs with the default minimum-stability: stable requirements (`omnisense/omnibase` ^5.1, `omnibridge/symfony`
  ^1.1, `omnibase/admin` ^1.0, `omnisense/omnistate`, `omnistate/vies` and `omnistate/annuaire-entreprises` ^1.0), a
  branch alias, no `minimum-stability: dev` left to the sites, no vcs repository.
- `omnibridge/doctrine` ^1.0, `doctrine/doctrine-bundle` and `symfony/doctrine-bridge` required: the repositories
  extend omnibridge/doctrine's `ServiceEntityRepository`, the admin forms use `EntityType`.
- require-dev and suggested: `omnisense/omnitrade` ^1.1 (saved methods), `omnisense/omnibus` ^2.0.
- CI: glitchr-studio/ci's package workflow (the bundle installed alone, composer validate, PHPUnit, PHPStan against
  its baseline, a consumer install without require-dev) and its release workflow.

### Added
- A saved method charged with no page (omnisense/omnitrade 1.1's `Payment::$savedMethod`): a
  `PaymentPreparingEvent` listener sets `$savedMethod` and `$customer` (the provider's customer it
  belongs to), and may set `$returnUrl`, where the bank sends its buyer back after its own check
  (3-D Secure), in place of the marketplace's return page. The bridge passes them only to an
  omnitrade that knows saved methods; the rest of the payment is built as before, and
  `Checkout::settle()` takes the answer as for any payment (paid, refused, or a redirect to the
  bank's page, the webhook then confirming the order). `PaymentPreparingTest`.
- The billing period of services: a line gives `'period' => ['start' => 'Y-m-d', 'end' => 'Y-m-d']`, the invoice's
  period follows (`Invoice::getBillingPeriod()`, the earliest start to the latest end). The Factur-X carries it
  (BT-73/BT-74) and each line's (BT-134/BT-135); the PDF prints « Période de facturation : du … au … », and when every
  line is a service (`Invoice::isServices()`) its date reads « Date de réalisation des prestations » in place of
  « Date de la vente ». Lines without a period (an order's) read as before. No schema change. `BillingPeriodTest`.
- An invoice without an order: `Invoices::issueFor(InvoiceSource $source, ?\DateTimeImmutable $at, ?\Closure $issued)`
  issues what an application sells of its own (omnibase/forge's hours, a subscription) in the shop's series, under the
  same lock: `Model\InvoiceSource` gives the buyer, lines, totals, completion date, store, nature of the operations and
  mentions of its own; marketplace writes the seller and every mention from its settings, as for an order's invoice.
  `Invoices::compose()` shows what it would issue. `InvoiceComposer::sellerFor()`, `buyerOf()`, `mentionsFor()` and
  `creditMention()` are the order-free pieces `seller()`, `buyer()` and `mentions()` now call; their output for an
  order is unchanged, but for a blank VAT number (`VatCustomerInterface`), read as none. `InvoiceSourceTest`.
- Invoices issued through an approved platform (plan 0, chantier I, the emission side; mandatory for small and medium
  companies on 2027-09-01), with omnisense/omnibill only: `marketplace.invoice.gateway` names an approved platform
  (omnibill/afnor) and `email_gateway` where the invoices that are no e-invoice go. `Enum\InvoiceRoute` tells an
  e-invoice (a company established in France) from a sale to a private person or abroad; an e-invoice is addressed
  through the platform's directory (`Lookup`: the buyer's electronic address in the Factur-X, BT-49, with the seller's,
  BT-34, and the invoicing frame, BT-23), its SIREN checked (form, company register), deposited once, its flow, rule,
  address and file fingerprint kept on `InvoiceFlow`. Its lifecycle: deposited or rejected and why (`refresh()`, the
  webhook), refused, approved or paid by the buyer (`receiveStatuses()`, the shop's own cursor in
  `InvoiceInbox`); shown on the invoice's and the order's screens with what to do; a rejected or refused invoice
  corrected by a credit note and a new invoice (`Invoices::reissue()`, the back office's "reissue"). "Encaissée"
  declared when omnitrade confirms the payment (`InvoicePaidListener`) or at once for an invoice already paid, kept
  pending until the application writes the lifecycle message (`LifecycleMessageInterface`: the CDAR is written
  nowhere here) and sent again by `marketplace:invoice:status`.
- `marketplace.invoice.email_gateway`, `marketplace.invoice.seller.electronic_address`, `electronic_address_scheme`.
- E-reporting (`marketplace.invoice.vat_regime`): `Invoice\Transmission\EReporting` collects, period by period as the
  regime sets them, the sales to private persons by day, category and rate, the sales to companies abroad invoice by
  invoice, and the payments of services, into `Entity\EReport`; submitted to the platform (`Report`) when the
  application writes the file (`EReportWriterInterface`), kept collected otherwise. `marketplace:invoice:ereport`,
  `EReportCrudController`.

- omnisense/omnibill 1.2 adopted. A deposit whose answer is lost after it left (`OutcomeUnknownException`) is kept as
  `InvoiceFlow::OUTCOME_UNKNOWN` and looked up by the invoice's number (`FindFlow`) at once, on refresh, by the
  webhook and before any new send: deposited again only once the platform says it has none, `SEARCH_DELAY` after. A
  declared status whose answer is lost is not sent again by itself (`InvoiceFlow::declaredUnknown()`); an e-reporting
  period is looked up by its trackingId the same way (`EReporting::OUTCOME_UNKNOWN`). `receiveStatuses()` asks for the
  lifecycle flows only (`Receive`'s kinds): the suppliers' invoices are no longer downloaded. "Encaissée" carries the
  amount received at each VAT rate (`StatusChange::$amounts`).
- What the platform cannot settle after an answer lost is settled by a person on the invoice's screen. A deposit whose
  outcome is unknown on a gateway that cannot look it up (no `FindFlow`), or whose lookup answered nothing to rely on
  (a `ProviderException`, kept as `InvoiceFlow::isLookupInconclusive()`), no longer stays blocked: « Reçue par la
  plateforme » with the platform's flow id keeps it as deposited, « Absente : déposer de nouveau » deposits it again,
  once (`InvoiceTransmission::confirmDeposit()`, `Invoices::awaitsConfirmation()`, `confirmDeposit`). A declared
  status whose answer was lost: « Reçu par la plateforme » marks it sent, « Absent : renvoyer » sends it again, once
  (`InvoiceTransmission::confirmStatus()`, `confirmStatus`), as omnibase/ledger's suppliers' invoices do. Both POST
  with the admin action's CSRF token, translated en and fr.

### Fixed
- The credit note of an invoice without an order (`issueFor()`, or its order deleted since) names the invoice it
  cancels, then the reason, the exemption and the nature of the operations that invoice stated
  (`InvoiceComposer::operationOf()`): it carried the reason alone. A reason that already begins with that mention (what
  omnibase/forge passed) is written once. `InvoiceSourceTest`.
- The Factur-X lines are self-consistent: quantity times net price is the line's amount. Quantities and prices take
  the decimals a line needs (`FacturX::decimals()`, up to six and four): an hours line of 4h25 at 90.00 (397.50)
  carries 4.4167 hours, no longer 4.42 (397.80); a line's `unit` (`HUR`) is written, a piece (`H87`) by default.
- The invoice's PDF printed an hours line's quantity as the raw decimal (4.4167): a line that gives its `minutes`
  (unit `HUR`) now reads « 4 h 25 » there (`invoice_quantity`); the Factur-X XML keeps 4.4167 `HUR`.
- `marketplace:invoice:status` without arguments queried fields the invoice does not have (`flowReference`,
  `lifecycleStatus`): it now reads the transmissions not final, then receives the buyers' statuses and sends the
  pending ones.

### Changed
- `InvoiceFlow` (mapped only with omnisense/omnibill; no site has its table yet) gains `rule`, `recipientAddress`,
  `fileSha256`, `declared`; `marketplace_invoice_inbox` and `marketplace_ereport` join it. A site that installs the
  family creates the three with `make:migration`.
- The tests register omnisense/omnibill and omnisense/contracts when the host has them not (`tests/omnibill.php`, from
  `OMNIBILL_PATH`, `~/Sites/omnibill` or `/srv/omnibill`), so that the invoices' transmission tests run in
  omnisense/omnibase's harness: there the test container is compiled again with the family, its tables of the
  transmission created by the tests (`TransmissionSchemaTrait`), and the console processes a test starts get the same
  autoloading (`auto_prepend_file`); `memory_limit` 1536M.

### Changed
- `QuoteCrudController` numbers a new quote in `persistRecord()`, omnibase/admin's write hook on the persistence the site
  chose, in place of the former `persistEntity(EntityManagerInterface)` (deprecated since the admin's step B1a); its
  repository is given by `setQuotes()`. Needs omnibase/admin from its step B1a.
- `OrderCrudController`'s "cart" filter says its condition in the core's finder language (`Filter::matchWith()`: the
  state LIKE, or NOT LIKE, 'ORDER_CART%'), which every persistence reads; `applyWith()` keeps the same condition for a
  list still built on Doctrine's QueryBuilder (omnisense/omnibase 4.x). tests/Controller/OrderCartFilterTest.

### Changed
- Accepts omnisense/omnibase 5.0 (`3.0.*-dev || 4.0.*-dev || 5.0.*-dev`; plan "omnibase agnostic", step S): the bundle runs
  unchanged on it, `Base\Bundle\AbstractBaseBundle` and the other former names it uses being aliases of
  omnibridge/symfony's classes there. The sites on 4.x resolve as before.
- `Product` and `Review::__autocomplete()` render through omnibridge's `Views` (`Runtime::views()`: omnibridge/twig's
  `TwigViews` under Symfony, omnisense/omnibase 4.x step F5a) where the runtime answers it, BaseTrait's deprecated
  `getTwig()` otherwise (the core 3.x): the same template, the same HTML.
- `Brand`, `Order`, `Product`, `Review` and `Store::__toLink()` link through `Base\Contract\Link::to()` (the Urls contract; the same address under
  Symfony, in the core 3.x and 4.x) instead of BaseTrait's `getRouter()->generate()`, which the
  core deprecates since BaseTrait names contracts only (omnisense/omnibase 4.x, step F2f).

### Fixed
- README: the package's name, omnibase/marketplace (the title was base-bundle-marketplace), and
  the omnisense/* families it works with (omnisense/omnitrade, omnisense/omnibus,
  omnisense/omnishield, omnisense/omnistate) in place of their former glitchr/* names and the
  abandoned gitlab.glitchr.dev links; the demo image named omnibase-marketplace-demo.
