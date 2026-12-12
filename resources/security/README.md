# Bundled security data

`common-passwords.txt`: passwords of 12 or more characters from the npm
package `password-blacklist` 1.1.1 (MIT, Jonathan Ong), which is derived from
SecLists (https://github.com/danielmiessler/SecLists, MIT). Lower-cased and
de-duplicated. Shorter passwords are already rejected by the minimum length.
Integrity of the npm tarball was verified against the registry's SHA-512.

`trusted-keys.json`: the Ed25519 public keys whose package signatures are
trusted (ADR-029), as `{"keys": {"key-id": "<base64 public key>"}}`. It is
empty until a vendor signing key exists; sites add their own keys under
`security.extensions.trusted_keys` in `config/security.php`.
