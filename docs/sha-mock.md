# SHA Integration (Mock)

SHA (Social Health Authority) verification sits behind the `App\Services\Sha\ShaGateway` interface. Today the only driver is an **offline mock** (`SHA_DRIVER=mock`, the default). It makes no network calls and returns realistic, **deterministic** data: the same ID always returns the same member.

## Test identities

| Identification number | Result |
|---|---|
| ends in **0**, e.g. `12345670` | **Not registered on SHA** → 404. Register manually |
| ends in **9**, e.g. `12345679` | Member found, coverage **inactive** |
| `00000000` | **SHA unavailable** → 503. Register manually |
| anything else, e.g. `12345678`, `28765432` | Active **SHIF** principal member |
| any **birth certificate** number | Child (under 18), `member_type: beneficiary` |

**OTP:** `123456` (configurable with `SHA_MOCK_OTP`). Codes expire after 5 minutes, allow 3 attempts and work once.

The mock returns: CR number (`CR` + 10 digits), first/middle/last name, gender, date of birth, phone, county and sub-county, identification, and membership (status, scheme `SHIF`, member type, registration date).

## Swapping in the real SHA API

1. Implement `ShaGateway` (`requestConsent()` and `verify()`), e.g. `App\Services\Sha\HieShaGateway`, using SHA / HIE credentials from `config/services.php`.
2. Add the driver to the `match` in `AppServiceProvider::register()` and set `SHA_DRIVER=hie`.
3. Map SHA errors to `ShaException::notFound()`, `unavailable()`, `wrongCode()` and `expired()`, so the registration API and its messages stay the same.

The registration endpoints, audit logging, the coverage records and the frontend don't change.
