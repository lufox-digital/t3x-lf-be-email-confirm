# Changelog

## [Unreleased]

## [0.1.1] - 2027-01-02

### Added

- German labels, messages and emails. The emails use the backend language of the user who
  changes the address.

### Changed

- The user name and the new address in the HTML email are no longer bold.

## [0.1.0] - 2026-12-23

### Added

- Confirmation of a new email address in the user settings with two 6-digit codes: one sent
  to the current address and one sent to the new address. A user without an address gets
  one code at the new address.
- The password (TYPO3 step-up authentication) is asked before the codes are sent and before
  they are used.
- Confirmation page with the pending address, a field for each code, confirm, cancel
  and a way back to the user settings that keeps the change pending.
  A message about wrong or missing codes is linked to the code fields for assistive technology.
- Limits: code expiry after 15 minutes, five wrong entries per pending change, and per user
  about 3 code requests and about 5 code entries per hour.
- Extension configuration `disallowEmailChange` and support for the User TSconfig
  `setup.fields.email.disabled = 1`: the extension rejects the change on the server and ends
  a pending change.
