# PlateBook

PHP and MySQL archive for microplate experiments. One lab book can hold kinetic, viability, binding, growth, ELISA, and high-throughput screens. Researchers sign in, keep a shelf of books, and record, fit, and report assays.

This was the CMPS 460 database project. The database connection in `includes/db.php` uses local MySQL as `root` with an empty password and creates the `kinetic_assay` database on first run. The demo accounts are seeded with the password `archive`.

## Run

From this folder, with PHP and MySQL running:

```text
powershell -File serve.ps1
```
