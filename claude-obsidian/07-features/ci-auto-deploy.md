# Automatisches Testen + Einspielen (GitHub Actions → Hostinger)

Stand: 2026-12-03 · Anlass: Live-Stand hing tagelang beim 02.12., weil Hostinger-Auto-Deploy nicht auslöste.

## Ablauf (`.github/workflows/deploy.yml`)
Bei jedem Push auf `main` (außer nur Doku/Flutter/Obsidian) und manuell (workflow_dispatch):
1. **Tests** (ohne DB/Netz): `php -l` aller Dateien, `tests/ci/twig_check.php` (alle Twig-Vorlagen parsen), `tests/ci/run_tests.php` (Mahnwesen created_by, PDF-Schriftzug-Pfade, Mail-Fehlerdetails, healthz).
2. **Einspielen**: POST an Secret `HOSTINGER_DEPLOY_WEBHOOK` — **mit JSON-Body** `{"ref":"refs/heads/main"}`. Ohne Body antwortet Hostinger `400 Bad Request` (getestet 03.12.).
3. **Live-Prüfung**: `tests/ci/smoke_live.sh` wartet (max. 7 min), bis `https://app.therapano.de/healthz.php` den Commit des Pushes meldet, prüft dann öffentliche Seiten und (mit `DEMO_USER`/`DEMO_PASS`) Login + 9 Praxis-Seiten — nur lesend.

## Secrets (einmalig von Florian in GitHub → Settings → Secrets and variables → Actions)
- `HOSTINGER_DEPLOY_WEBHOOK` – Deploy-Adresse aus hPanel → therapano.de → Git. **Nie ins Repo** (Repo ist öffentlich).
- `DEMO_USER`, `DEMO_PASS` – Demo-Praxis „Max Musterman“. Passwort nie in Dateien.
Über den Claude-Proxy lassen sich GitHub-Secrets/Hooks nicht setzen → muss Florian machen.

## `/healthz.php`
Eigenständig (ohne Framework), liest `.git/HEAD` → `{"ok","commit","php","time"}`, no-store. Keine Praxisdaten.

## Manuell (Claude)
- Deploy: Webhook per JSON-POST oder Connector `hosting_git_deploy-website-repository`.
- Prüfen: `EXPECTED_COMMIT=$(git rev-parse HEAD) DEMO_USER=… DEMO_PASS=… bash tests/ci/smoke_live.sh`
- 03.12.: Webhook ausgelöst → Commit 78e7022 live, Live-Prüfung komplett grün.

## TODO
- [ ] Secrets eintragen (Florian)
- [ ] Tests erweitern, wenn neue Features kommen (Befund-Upload, Rechnungsentwurf, …)
