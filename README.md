# A-Liga – dansk kvindefodbold

PHP-side der samler resultater, stillinger, livescore og UEFA-data for dansk kvindefodbold.

## Filer

| Fil | Indhold |
|---|---|
| `index.php` | Indgang – inkluderer `aliga-results.php` |
| `aliga-results.php` | Henter data (A-Liga, Bold.dk, UEFA, DBU) og viser fanerne |
| `aliga-historik.php` | Danske mestre og pokalvindere gennem tiden (Statistik-fanen). Tilføj en række, når en sæson eller finale er afgjort |
| `aliga-landshold.php` | Manuelle landsholdsdata for spillere, som Wikipedia mangler (Hold → Spillere/Landshold). Vinder over de automatiske data |
| `aliga-menu.php` | Menuen (ikonet øverst til højre) som JSON: hvem der er logget ind og links fra `adgang_projekter()`. Kræver det fælles adgangssystem i `/Web/admin/`; uden tilmelding eller adgang vises menuen ikke, men resten af siden er offentlig |
| `config.example.php` | Skabelon til `config.php` (ligger kun på serveren) |

## Konfiguration

`config.php` ligger kun på serveren og er i `.gitignore`. Koden læser:

- `db` – MySQL-forbindelse (PDO)
- `tables['LivescoreIDs']` – navnet på tabellen med de turnerings-/gruppe-/stage-ID'er,
  der filtrerer Livescore-fanen

## Database

```sql
CREATE TABLE LivescoreIDs (
  ID           INT AUTO_INCREMENT PRIMARY KEY,
  TurneringsID INT NOT NULL DEFAULT -1,   -- -1 = alle
  GruppeID     INT NOT NULL DEFAULT -1,   -- -1 = alle
  StageID      INT NOT NULL DEFAULT -1,   -- -1 = alle
  Turnering    VARCHAR(255) NOT NULL DEFAULT '',
  Beskrivelse  VARCHAR(255) NOT NULL DEFAULT ''
) DEFAULT CHARSET=utf8mb4;
```

## Deploy

Push til `main` deployer via FTPS til `public_html/Web/aliga/` (se `.github/workflows/deploy.yml`).
