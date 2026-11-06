<?php

// Overrides used by tests (temp dirs); null = production defaults under storage/app.
return [
    'mirror_path' => env('VAULT_MIRROR_PATH'),
    'migration_dir' => env('VAULT_MIGRATION_DIR'),
];
