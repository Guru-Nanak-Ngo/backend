<?php

return [

    /*
    | Seed demo logins and test data (staff, patients, clinics, appointments,
    | visits, tags). Runs on every deploy via bin/release.sh and is idempotent.
    | Set SEED_DEMO_DATA=false once the hospital goes live with real data.
    */
    'demo_data' => (bool) env('SEED_DEMO_DATA', true),

];
