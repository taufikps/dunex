# Dunex

## Build and publish the container image

Every push to `main` builds the image and publishes these tags:

- `pocdunex.azurecr.io/dunex:latest`
- `pocdunex.azurecr.io/dunex:<commit-sha>`

The workflow also supports a manual run from the GitHub Actions tab.

### One-time ACR and GitHub setup

1. Get credentials that can push to the `pocdunex` registry. Prefer a dedicated service principal with only the `AcrPush` role; the ACR admin account is broader and should only be used if appropriate.
2. In the GitHub repository, open **Settings → Secrets and variables → Actions → New repository secret** and add:
   - `ACR_USERNAME`: the registry username (or service principal client ID)
   - `ACR_PASSWORD`: the corresponding password or client secret
3. Keep these values in GitHub Secrets; do not commit them to the repository.

This workflow logs in directly to ACR, so it does not need an Azure subscription ID or Azure CLI login.
After adding the secrets, rerun a failed workflow from the GitHub Actions page or push a new commit to `main`.

### Runtime configuration

Configure the application through App Service **Environment variables** (Application settings). Do not put credentials or Power Automate trigger URLs in source control or the container image.

Required database settings:

- `DB_HOST`: reachable MySQL server hostname (not `127.0.0.1` for an Azure-hosted database)
- `DB_PORT`: normally `3306`
- `DB_NAME`: database containing the application's existing invoice and purchase-order tables
- `DB_USER` and `DB_PASSWORD`: a database account with permission to create `app_users` and `app_settings` and alter the invoice and purchase-order tables on first startup
- `DB_SSL_CA`: set to `/etc/ssl/certs/ca-certificates.crt` to verify Azure MySQL's TLS certificate

Optional application settings include `APP_MODE`, `FLOW_URL`, `UPLOAD_FLOW_URL`, `VALIDATE_FLOW_URL`, `POST_URL`, `AZURE_STORAGE_ACCOUNT`, `AZURE_STORAGE_CONTAINER`, `MAX_MB`, and `HTTP_TIMEOUT`. Both upload and validate actions require `AZURE_STORAGE_ACCOUNT_KEY`; they upload the selected files to Azure Blob Storage before calling their respective Power Automate URL with `{"message":"Analisa File"}`. The Blob account and container default to `pocdunnex` and `uploads`; configure the account key as a protected App Service setting or Key Vault reference. Store passwords and signed trigger URLs as protected App Service settings or Key Vault references. The MySQL server must be reachable from the App Service and allow its network connection.

For local development, the application falls back to `127.0.0.1`, database `erp_threeway`, and MySQL user `root` when the corresponding environment variables are unset. These defaults are not suitable for App Service.

### Fixing existing table IDs

If inserts fail because `id` has no default value, run `database/enable_id_auto_increment.sql` against the application database using MySQL Workbench or the MySQL CLI. Run it as a database administrator. It checks `purchase_orders.id` and `invoices.id`, preserves their existing integer types, and only enables `AUTO_INCREMENT` when each ID is already `NOT NULL` and has a single-column unique key. It stops rather than guessing if the schema does not meet those conditions.
