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

The image includes `config.example.php` as a safe default `config.php`. The application still needs a reachable MySQL database and valid settings to run. Supply a deployment-specific `config.php` at runtime; do not commit it. The Docker build excludes local `config.php` and uploaded files.
