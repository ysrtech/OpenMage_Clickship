# ClickShip real-time rates for OpenMage

Shipping carrier `clickship_rates`: posts the cart (origin = Shipping Settings > Origin,
destination, items) to ClickShip (`https://app.clickship.com/realtimerates/magento/<marketplace id>`)
and offers the cheapest service, or every service (setting). Responses are cached 15 minutes.

Settings (System > Configuration > Shipping Methods > ClickShip Real-Time Rates, per website):
marketplace ID, title, rates shown, **free shipping promotion** (from an order amount: free when
the rate is at most the credit, else the rate minus the credit; titles of both), product ids of
the legacy site (see below), countries, error message, timeout. The credit is a fixed amount, or a percent of
the order amount ("Shipping credit (% of order amount)", e.g. 10: we cover up to 10% of the order).

Prices come back in CAD; a website with another base currency gets them converted with the
store's currency rates (Currency Rates must have the rate).

ClickShip looks products up by id in its own catalog. After a data migration the product ids
change: "Product ids of the legacy site" sends the legacy ids from the import map
(`capital_merge_map`) until ClickShip's catalog is synced with this site.

Version 2.0 is a rewrite of ClickShip's Magento 1 module (1.0.0) for OpenMage 20 / PHP 8.4: the
$89 / $20 promotion that was hard-coded became settings, guest e-mail/phone were not sent
(typo), curl instead of Zend_Http_Client.

ClickShip quotes from its own catalog: a product it does not know (by product id) gets no service, and the weight
sent with the items does not change the quote. New products need to be in ClickShip's catalog, with their weight
and box size, before they can be quoted.
