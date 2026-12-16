<?php

return [
    'wrong_drivers' => 'El origen tiene que ser Postgres y el destino MySQL (origen: :source, destino: :target). Revisá LEGACY_DB_URL y DB_CONNECTION.',
    'from' => 'Desde (Postgres)',
    'to' => 'Hacia (MySQL)',
    'schema_mismatch' => 'Las dos bases no tienen las mismas migraciones: :migrations. Corré `php artisan migrate` en MySQL antes de copiar.',
    'target_not_empty' => 'La base MySQL ya tiene datos en: :tables. La copia solo corre sobre una base recién migrada y vacía.',
    'rows' => ':count filas',
    'confirm' => '¿Copiar estos datos a la base MySQL? En Postgres no se cambia nada.',
    'compare' => 'Postgres :from · MySQL :to',
    'verified' => 'Las dos bases tienen exactamente los mismos datos.',
    'differences' => 'Hay diferencias entre las bases. No conectes la app a MySQL hasta revisarlas.',
];
