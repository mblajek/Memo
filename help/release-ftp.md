# Wgrywanie wydań przez ftp:

- przebudować kontener: `docker compose up --build`
- wykonać komendę: `php scripts/buid_release.php`
- do `x-new` skopiować zawartość foldery `release/memo`
- zawartość `x-old` przenieść do `x-old/xxx`
- wszystko (oprócz `x-*` i `.env`) przenieść z `/` do `x-old`
- wszystko z `x-new` przenieść do `/`
- sprawdzić, czy nie został zgubiony `.env`
