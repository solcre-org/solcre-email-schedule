# Solcre Email Schedule

## SMTP encryption

Every SMTP connection is encrypted and the server certificate is verified:

- `transport.smtp.SECURE` set to `'ssl'`, or `PORT` 465, uses implicit TLS.
- Anything else, including a missing or empty `SECURE`, requires STARTTLS: when the server does not offer it,
  or an attacker strips it, the send fails instead of sending the login in clear text.

To allow plaintext SMTP, set `'ALLOW_UNENCRYPTED_SMTP' => true` under `transport.smtp` and leave `SECURE` empty.

## Templates

Smarty templates run in a sandbox: no PHP functions beyond `escape`, `count`, `nl2br`, `ucfirst` and
`utf8_decode`, no superglobals or constants, no `{fetch}`, `{extends}`, `{eval}`, `{include_php}`, `{insert}` or
`html_*` tags, and no files outside `TEMPLATES_PATH.EMAILS`. Template data reaches the template as arrays and
scalars only.
