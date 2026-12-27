# Changelog

## 1.0.3 - 2026-12-27

- Improved: if you accept a payment that is too low in your NoHoldPay dashboard, the order page now says at once that the payment needs your decision. The message goes away when you mark the order paid. As before, the module never marks such an order paid by itself.
- Improved: the explanation for such a payment is clearer.

## 1.0.2 - 2026-08-21

- First release on GitHub, for PrestaShop 8.0 to 9.1.
- Fixed: in shops that sell in a currency other than their default one, small rounding differences are now measured in the currency of the payment.
- Fixed: a payment the buyer has not made yet is no longer shown as a failure.
- Fixed: the link back to an unfinished payment now appears on the default theme of PrestaShop 9.
- Improved: status messages are clearer, and amounts show their full decimal places.
