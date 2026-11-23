---
title: "Installation"
order: 10
---

# Installation

## Requirements

PHP 8.2 or later, Symfony 7.4 or 8 (config, dependency-injection, form,
http-kernel, security-bundle, lock), omnisense/omnibase 7.2 (PHP 8.4),
omnibridge/symfony 3.2, omnipack/admin 2.x and omnisense/omnistate 1.x (the
registers' family: a business customer's VAT and company numbers). The bundle
presumes no provider: since 3.0 everything else is optional, and since 4.0 no
Doctrine package is required - the persistence is the site's choice.

Optional (`suggest`), each switched on when installed:

| Package | What it brings | Without it |
|---|---|---|
| omnibridge/doctrine or omnibridge/eloquent | the persistence: Doctrine's ORM (the site requires doctrine/orm and doctrine/doctrine-bundle itself) or Illuminate's database | one of the two is needed; the bundle names neither |
| dompdf/dompdf | the invoices and quotes printed as PDFs (`Base\Response\PdfResponse`) | an invoice is its page (`/factures/{number}`), its e-mail carries its link alone |
| horstoeko/zugferd | the invoices' Factur-X (EN 16931), attached to their PDF | the PDF carries no XML; an approved platform (omnibill/afnor) needs it |
| omnistate/annuaire-entreprises | a SIREN/SIRET looked up at the State's register (`Service\CompanyRegistry`) | the register is "unavailable": the number is kept as typed |
| omnistate/vies | an EU VAT number checked at VIES (`Service\VatNumbers`) | the check is "unavailable": no reverse charge is confirmed |
| omnisense/omnitrade | payments (omnitrade/stripe, omnitrade/paypal...) | no gateway but the bundle's own |
| omnisense/omnibus | carriers (omnibus/mondial-relay, omnibus/ups...) | shipping methods without a carrier |
| omnisense/omnibill | sending the invoices (omnibill/email, omnibill/afnor) | the bundle's own e-mail |
| omnisense/omnisign | signing a quote in the page | accepting a quote is a click |

A shop that invoices installs the engines it needs:

```bash
composer require omnibridge/doctrine dompdf/dompdf horstoeko/zugferd omnistate/annuaire-entreprises omnistate/vies
```

## The bundle

```bash
composer require omnipack/marketplace
```

```php
// config/bundles.php
Base\Marketplace\MarketplaceBundle::class => ['all' => true],
```

## The routes

`MarketplaceBundle::getPath()` is the package root, so the path includes
`src/`:

```yaml
# config/routes.yaml
marketplace_controller:
    resource: "@MarketplaceBundle/src/Controller/Client"
    type: attribute
    prefix: /
```

## The seller

Products, stores and orders point at
`Base\Marketplace\Model\MerchantInterface`, which only asks for
`getCompanyName()`; bind it to a class of the application:

```yaml
# config/packages/doctrine.yaml
doctrine:
    orm:
        resolve_target_entities:
            Base\Marketplace\Model\MerchantInterface: App\Entity\User
```

## The schema and the assets

The entities (`src/Entity`) and their enum column types (`src/Enum`) are
found by themselves, on either persistence. With Doctrine, a migration:

```bash
bin/console doctrine:migrations:diff
bin/console doctrine:migrations:migrate
```

With omnibridge/eloquent, the tables are made from the entities' description
(an empty database), then brought to it after an upgrade:

```bash
bin/console omnibridge:schema:create
bin/console omnibridge:schema:update --force
```

```bash
bin/console assets:install
```

## The configuration

Every key has a default ([Configuration reference](configuration.md)). The
shop's own:

```yaml
# config/packages/marketplace.yaml
marketplace:
    default_currency: EUR     # a store's currency wins over this
    products_per_page: 24
    orders_per_page: 20
    cart_max_quantity: 99     # per line; Product::getMaxQuantity() can lower it
    guest_cart: false
    quick_order: { enabled: true, link_ttl: 2592000 }
    gateways:                 # settings per payment method, keyed by its slug
        virement:
            currencies: [EUR] # keeps the method off orders in other currencies
            instructions: "IBAN FR76 ..., reference of the order in the label."
```

## The layout

The pages extend `layout1.html.twig` and fill its `content`, `aside`, `title`
and `stylesheets` blocks. Every class is `.marketplace-*`, driven by custom
properties on `.marketplace`; a store's page also carries
`.marketplace-store-<slug>`. A site overrides any template under
`templates/bundles/MarketplaceBundle/client/` (`_price`, `_product_media` and
`_banner` exist for that), calling the original with `@!Marketplace/client/...`.

## The cron

The commands that run on a schedule are given with their cron lines where
they are explained: `marketplace:subscriptions --sync` in
[Plans, subscriptions, rights and credits](plans.md),
`marketplace:referrals` in [Referrals](referrals.md),
`marketplace:wishlist:refresh-prices` in [Lists of wishes](wishlists.md);
every command is listed in the [reference](reference.md#commands).

## The demo

The repository holds a demo application under `example/app/` and a
`Dockerfile` that builds it: the `bundles.php`, `routes.yaml`,
`doctrine.yaml`, `security.yaml` and `marketplace.yaml` an application needs,
a gateway of its own (`src/Payment/DemoGateway.php`) and a user with a
username.
