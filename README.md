# Lastprofil-Analyzer

Web-Anwendung zur professionellen Analyse von Energie-Lastprofilen, EPEX-Spotpreisen
und Wirtschaftlichkeitsberechnungen. Nutzer laden Lastgang-Dateien (CSV/Excel) hoch,
die App berechnet Kennzahlen, visualisiert die Profile und vergleicht sie mit
historischen Spotpreisen.

## Tech-Stack

- **Frontend:** React 18 + TypeScript, Vite, Tailwind CSS, Lucide-Icons
- **Charts:** Recharts
- **Datei-Parsing:** PapaParse (CSV), SheetJS/xlsx (Excel), eigener EPEX-Parser
- **PDF-Export:** jsPDF + html2canvas
- **Backend / Daten:** PHP + MySQL bei Hostinger (Ordner `public/api/`)
- **Performance:** Web Worker für die Aggregation großer Datenmengen

## Lokales Setup

Voraussetzung: Node.js (Version 18 oder neuer), npm und PHP 8.1 oder neuer
(mit den Erweiterungen `pdo_sqlite`, `curl` und `openssl`).

```bash
# 1. Abhängigkeiten installieren
npm install

# 2. Lokale Server-Konfiguration anlegen (SQLite, wird nicht eingecheckt)
cp server/config.example.php server/config.local.php
#    In config.local.php ein admin_token mit mindestens 32 Zeichen eintragen.

# 3. API starten (Terminal 1)
php -S 127.0.0.1:8081 -t public

# 4. Entwicklungsserver starten (Terminal 2); /api wird an Port 8081 weitergereicht
npm run dev

# Weitere Befehle
npm run build     # Produktions-Build nach dist/ (inklusive api/)
npm run preview   # Build lokal vorschauen
npm run lint      # ESLint
```

Umgebungsvariablen (`.env`) braucht die App nicht mehr.

## Projektstruktur

```
project/
├── src/
│   ├── components/      # React-Komponenten (Dashboard, Upload, Charts, ...)
│   ├── lib/             # Geschäftslogik: Parser, KPI-Berechnung, API-Zugriff (backend.ts)
│   ├── workers/         # Web Worker für Daten-Aggregation
│   ├── types/           # TypeScript-Typen
│   └── App.tsx          # Einstiegspunkt der App
├── public/api/          # PHP-API, landet beim Build unverändert in dist/api/
├── server/              # Konfigurationsvorlage; echte Konfiguration nie einchecken
└── ...                  # Vite-, Tailwind-, TS-Konfiguration
```

## Backend (PHP + MySQL)

Die API liegt auf derselben Domain wie die App unter `/api`:

- `auth.php` – Anmeldung per Sitzungs-Cookie, Passwort setzen über Einladungslink
- `admin.php` – Benutzerverwaltung für den Betreiber (Header `X-Admin-Token`)
- `spot-prices.php` – Spotpreise des angemeldeten Benutzers (API-Abruf oder CSV-Upload)
- `energy-charts.php` – Abruf der Energy-Charts-API mit gemeinsamem Zwischenspeicher

Die Tabellen legt die API beim ersten Aufruf selbst an. Lastprofile liegen
weiterhin nur im Browser (`localStorage`).

### Benutzer anlegen

Es gibt keine offene Registrierung. Der Betreiber erzeugt einen Einladungslink,
über den der Benutzer sein Passwort selbst festlegt (7 Tage gültig; derselbe
Aufruf setzt auch ein vergessenes Passwort zurück):

```bash
curl -X POST -H "X-Admin-Token: <admin_token>" \
  -d '{"email":"name@example.com","full_name":"Vorname Nachname"}' \
  "https://<domain>/api/admin.php?action=invite"
```

### Deployment (Hostinger)

1. `npm run build`
2. `server/config.production.php` (Vorlage: `server/config.example.php`, mit den
   MySQL-Zugangsdaten) als `dist/api/config.php` dazulegen
3. Inhalt von `dist/` in das `public_html` der Website hochladen
