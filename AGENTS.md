# AGENTS.md

Bludit-3.x-Plugin (PHP, ohne Composer und ohne Build-Schritt). Der gesamte Code liegt in
`ghbackup/plugin.php`, die Metadaten in `ghbackup/metadata.json`, die Texte in `ghbackup/languages/`.

## Prüfungen

Diese Befehle führt auch `.github/workflows/validate.yml` aus, dort mit PHP 7.4, 8.0, 8.1, 8.2 und 8.3:

```bash
php -l ghbackup/plugin.php
php tests/credentials-test.php
BLUDIT_PATH=/pfad/zu/bludit-3.22.0 php tests/bludit-test.php
test "$(grep -c 'class pluginGhbackup' ghbackup/plugin.php)" -eq 1
test "$(grep -c 'private function isConfigured' ghbackup/plugin.php)" -eq 1
test "$(grep -c 'private function buildActionsWorkflow' ghbackup/plugin.php)" -eq 1
```

Ohne lokales PHP geht der Syntaxcheck über Docker:

```bash
docker run --rm -v "$PWD":/app:ro -w /app php:7.4-cli php -l ghbackup/plugin.php
```

`tests/credentials-test.php` prüft mit Dummy-Token, dass die Zugangsdaten des Plugins nicht ins Backup
gelangen. `tests/bludit-test.php` prüft Speichern, Backup und Scheduler mit den Klassen von Bludit 3.22.0
und einer lokalen GitHub-Attrappe (`tests/fake-github.php`), ohne Netzzugriff. Das Admin-Formular ist nicht
abgedeckt; Änderungen daran in einer Bludit-Installation prüfen und im PR angeben, was geprüft wurde.

## Regeln

- Der Code muss unter PHP 7.4 bis 8.3 laufen.
- Der Server braucht weder Git noch SSH noch Shell-Zugriff; keine Abhängigkeiten darauf einführen.
- Die Version steht in `ghbackup/metadata.json` und in `USER_AGENT` in `ghbackup/plugin.php`; beide gleich halten.
- Verhaltensänderungen in `README.de.md` und `README.en.md` nachziehen.

## Review guidelines

- GitHub-Token und Scheduler-Token dürfen nicht in Logs, Statusmeldungen, HTTP-Antworten, Workflow-Dateien
  oder Backup-Commits gelangen.
- Der HTTP-Scheduler muss ohne gültigen Token mit 401 ablehnen; Token-Vergleiche nur mit `hash_equals`.
- Ausgaben im Admin-Formular mit `htmlspecialchars` maskieren.
- Ein Backup darf im Ziel-Repository nur Pfade unterhalb des konfigurierten Präfixes ändern oder löschen
  und den Branch nie per Force-Update verschieben.
- Fehler der GitHub-API dürfen nicht als erfolgreiches Backup gemeldet werden.
- PHP-Syntax oder -Funktionen, die unter PHP 7.4 fehlen, sind Fehler.
