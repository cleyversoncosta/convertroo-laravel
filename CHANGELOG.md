# Changelog

## 0.2.0 - 2026-12-08

### Breaking

- Removed the `CONVERTROO_LIST` and `CONVERTROO_TAGS` env variables and the `list` / `tags` config keys. Pass `list` and `tags` directly to `addContact`, `addContacts` or `queue`. When `list` is omitted, list membership is left untouched.

## 0.1.0 - 2026-12-08

First release.

- Add one contact (`addContact`) or many (`addContacts`) with email, name, list and tags.
- Lists can be given by name or UUID.
- Queue a contact with `queue`.
- Unchanged contacts are tracked locally and not sent again.
- Events and logs for sent, skipped and rejected contacts.
