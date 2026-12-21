# Changelog

## Unreleased

### Added

- Confirmation of a new email address in the user settings with a 6-digit code sent to the
  current address, or to the new address when the user has none.
- Confirmation page with the pending address, code field, confirm and cancel.
- Limits: code expiry after 15 minutes, five wrong codes per pending change, and per user
  about 3 code requests and about 5 code entries per hour.
- Extension configuration `disallowEmailChange` and support for the User TSconfig
  `setup.fields.email.disabled = 1`: the extension rejects the change on the server.
