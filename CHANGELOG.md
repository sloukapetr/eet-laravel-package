# Changelog

## Unreleased

- SOAP send, response verification and `Eet::fake()`.
- CAEET renewal client and `Caeet::fake()`.

## 1.0.1 - 2026-12-11

- Receipt signing and response verification use OpenSSL. `robrichards/xmlseclibs` 3.1 is blocked by security advisories, and 5.0 cannot be installed next to `phpseclib` 4.
