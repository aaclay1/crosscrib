# Cross Crib Online

Live multiplayer Cross Crib (2, 3, 4 or 6 players). PHP + MySQL.

- `index.html` – the game; `scorekeeper.html` – solo score calculator
- `api.php` – game engine/API; `config.php` – DB connector
- `schema.sql` – first-time tables; `migration_players.sql` – adds 3/4/6-player columns (run once in phpMyAdmin)

## Setup
Create `config.local.php` on the server (never committed) defining DB_HOST, DB_NAME, DB_USER, DB_PASS.
