# Dunex

## Build and publish the container image

Every push to `main` builds the image and publishes these tags:

- `pocdunex.azurecr.io/dunex:latest`
- `pocdunex.azurecr.io/dunex:<commit-sha>`

The workflow also supports a manual run from the GitHub Actions tab.

### One-time Azure and GitHub setup

1. In Microsoft Entra ID, create an app registration/service principal and add a federated credential for this GitHub repository:
   - Organization/repository: `taufikps/dunex`
   - Subject: `repo:taufikps/dunex:ref:refs/heads/main`
   - Audience: `api://AzureADTokenExchange`
2. Assign the service principal the `AcrPush` role scoped to the `pocdunex` registry.
3. In the GitHub repository, open **Settings → Secrets and variables → Actions → Variables** and add:
   - `AZURE_CLIENT_ID`: the app registration's client ID
   - `AZURE_TENANT_ID`: the tenant ID
   - `AZURE_SUBSCRIPTION_ID`: the subscription ID containing the registry

No Azure client secret or ACR admin password is stored in the repository.

### Runtime configuration

The image includes `config.example.php` as a safe default `config.php`. The application still needs a reachable MySQL database and valid settings to run. Supply a deployment-specific `config.php` at runtime; do not commit it. The Docker build excludes local `config.php` and uploaded files.
