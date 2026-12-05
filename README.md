# Visit Prep: a patient portal SMART app for OpenEMR

An example SMART on FHIR app that a patient opens from OpenEMR's patient portal. Before a visit,
the patient reviews the medicines and allergies on file, says what has changed, adds anything
missing, and writes down questions for the visit. The app sends it all as one
QuestionnaireResponse, which OpenEMR holds for staff review until someone approves it.

It is small on purpose, so it can be read end to end and copied: plain PHP 8.1+, no
dependencies, no build step, no JavaScript.

## What it shows

- **Portal launch.** OpenEMR's portal opens the app with `iss`, `aud` and an opaque `launch`. The
  app asks for `launch` (not `launch/patient`), so the patient comes from the portal's launch, and
  OpenEMR gives that launch only to the patient it was made for.
- **Confidential client, PKCE S256.** The access token stays in the PHP session. The browser never
  sees it.
- **Reads.** Patient, active MedicationRequests, AllergyIntolerances, active Conditions and the next
  booked Appointment.
- **A patient app write.** A QuestionnaireResponse, held for review and tagged `held-for-review`.
  The app lists the patient's submissions as _waiting for review_ or _in your record_, and can
  withdraw one that is still held by setting `status` to `entered-in-error`.
- **The app decides what is written.** The patient, the Questionnaire and the records reviewed come
  from the token and the server. The form only carries the patient's answers for records the
  app showed, so a forged field changes nothing.
- **When a feature is off.** Without Patient App FHIR Writes the page is read-only and says why.
  Without the Questionnaire it says the practice hasn't set Visit Prep up yet.
- **Safe page defaults.** A strict Content-Security-Policy, CSRF tokens on every POST, and an
  allowlist of registered issuers, so a forged `iss` never receives a code.

## Requirements

- An OpenEMR with the patient portal SMART launcher
- For sending (optional): patient app writes, which OpenEMR has since #15162.
- PHP 8.1+ with curl, a web server, and HTTPS.

## Set up

1. **Install.** Put this folder on a web server so `public/` is reachable, for example
   `https://localhost/oe-visit-prep/public`. The `.htaccess` files deny everything outside
   `public/`; on nginx, make `public/` the root.
2. **Set up and register.** Open `https://<your-app-address>/setup.php`. The administration screens
   use the bundled Bootstrap 5.3.8 stylesheets locally; no CDN access is required. Create an administrator
   password using the one-time key stored on the server in `var/setup-key.txt`, then enter the
   public HTTPS app address and the OpenEMR FHIR address. The setup page discovers the server,
   registers Visit Prep, and saves the client credentials in the app's private state directory.
3. **Turn on in OpenEMR** (Admin → Config → Connectors):
   - the FHIR REST API and the patient portal;
   - to let patients send: **Patient App FHIR Writes**, set to _Confidential apps_ or _Confidential
     and public apps_, with **QuestionnaireResponse** ticked.
4. **Enable the client** in OpenEMR under Admin → System → API Clients. Return to the protected
   Visit Prep setup page and press **Check** beside the registered client. It reports whether
   OpenEMR currently offers the client and saves the last check result. Check is read-only: it
   never enables the client. If the registration API credentials are unavailable or OpenEMR
   cannot be reached, the page reports that rather than claiming the client is enabled.
5. **Add the Questionnaire** from the protected setup page. Enter the OpenEMR FHIR address and a
   staff access token with `user/Questionnaire.write` (for example from the API Explorer's
   Confidential client), then press **Check or add Questionnaire**. The page reports when it is
   already present or created; the token is sent only for this action and is not saved. If the
   staff token is unavailable, the CLI seed command remains an alternative:
   ```bash
   php bin/seed-questionnaire.php --iss=https://localhost/openemr/apis/default/fhir --token=<staff access token>
   ```
   Or POST `questionnaire/visit-prep.questionnaire.json` to `/fhir/Questionnaire` yourself.

### Local Docker development

The optional Compose setup is for local development only. It serves the app at
`https://openemr.test:9445`, keeps OAuth client metadata in a named volume, trusts the local
mkcert CA for OpenEMR's HTTPS endpoint, and uses the existing `development-easy_default` Docker
network. The app does not change OpenEMR settings; after startup, registration is performed from
the protected setup page and the client must still be enabled in OpenEMR.

Prerequisites: Docker Compose, the local OpenEMR development network, a trusted mkcert certificate
for `openemr.test`, and the mkcert root CA. Compose defaults to the existing local certificate
directory at `~/.local/share/oe-health-summary/tls` and mkcert's default CA directory at
`~/.local/share/mkcert`; set `OE_VISIT_PREP_TLS_DIR` or `MKCERT_CAROOT` only if yours differ.
Start the app and TLS proxy:

```bash
docker compose up --build -d
```

Open `https://openemr.test:9445/setup.php`. The first run shows how to retrieve the setup key from
the persistent app volume;

- Create an administrator password
- Connect to
  `https://openemr.test:9443/apis/default/fhir`. The app address defaults to
  `https://openemr.test:9445`. The local browser must trust the mkcert CA, and the app container
  uses the same CA to verify OpenEMR's certificate; TLS verification stays enabled. For OpenEMR API
  calls, use the FHIR base URL reachable on the shared Docker network, for example
  `https://openemr.test:9443/apis/default/fhir`.

The source is bind-mounted read-only for live development. Client data is persisted in the
`visitprep-state` volume, including the first-run setup key, administrator password hash, and
registered client credentials. Run the existing end-to-end harness in the app image with:

```bash
docker compose run --rm app php tests/e2e.php
```

Stop the local services with `docker compose down`; the named state volume remains.

## Use it

1. The patient signs in to the portal and opens **Health Apps**, then **Launch** next to Visit Prep.
2. OpenEMR asks the patient to sign in (Patient Login) and to allow access.
3. The patient answers for each medicine and allergy, adds what's missing and any questions, and
   sends.
4. Staff review it under **Miscellaneous → Patient App Submissions**. Approved, it is in the chart
   as a QuestionnaireResponse. Until then the patient can withdraw it.

## How it works

| File                                            | Role                                                                                                                                                     |
| ----------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `public/launch.php`                             | The launch URI. It checks the issuer is registered, discovers the SMART endpoints, and redirects to authorize with `launch`, `aud` and PKCE.             |
| `public/callback.php`                           | The redirect URI. It checks the state, exchanges the code with the client secret and verifier, and keeps the token in the session.                       |
| `public/index.php`                              | The review page: reads the record, sends the QuestionnaireResponse, withdraws a held one.                                                                |
| `src/Review.php`                                | What is read, how the Questionnaire is found (title plus canonical, as `url` or `identifier`), and how the response is built from the form.              |
| `src/Smart.php`, `src/Fhir.php`, `src/Http.php` | Discovery, PKCE, the token exchange, and FHIR calls.                                                                                                     |
| `public/setup.php`                              | First-run administrator setup and protected in-app OpenEMR registration.                                                                                 |
| `bin/register.php`                              | CLI alternative for dynamic client registration.                                                                                                         |
| `questionnaire/visit-prep.questionnaire.json`   | The Questionnaire: a group per medicine and allergy on file (name, record reference, a choice, a note), plus free text for what's missing and questions. |

OpenEMR publishes its own `url` for a Questionnaire it stores, so the app recognizes Visit Prep by
its title together with its canonical, whether that is in `url` or in an `identifier`
(`urn:ietf:rfc:3986`).

## Test

```bash
php tests/e2e.php
```

This runs the app against `tests/mock-ehr.php`, a small stand-in for OpenEMR's SMART, registration
read-back, and FHIR endpoints. It covers registration, client enabled/disabled checks and token
rotation, Questionnaire present/absent/create and permission failure, portal launch, review, send
held for review, withdraw, and a practice that doesn't accept app writes.

## License

GNU General Public License v3. See [LICENSE](LICENSE).
