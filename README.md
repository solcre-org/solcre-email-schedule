# Solcre Email Schedule

## SMTP encryption

Every SMTP connection is encrypted and the server certificate is verified:

- `SMTP_CREDENTIALS.SECURE` set to `'ssl'`, or `PORT` 465 (also for an `SmtpAccount`), uses implicit TLS.
- Anything else, including a missing or empty `SECURE`, requires STARTTLS: when the server does not offer it,
  or an attacker strips it, the send fails instead of sending the login in clear text.

To allow plaintext SMTP, set `'ALLOW_UNENCRYPTED_SMTP' => true` under `solcre_email_schedule`. Only then does an
empty `SECURE`, or an `SmtpAccount` built with `isTls` false, connect without encryption.
