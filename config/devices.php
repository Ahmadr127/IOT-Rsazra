<?php

return [

    // Probation after registration: a new device must send at least one valid
    // sensor value within this many seconds of being online, or the
    // registration is cancelled and the board goes back to "Perangkat baru
    // menunggu" (App\Services\RegistrationProbation). Minimum 10.
    'registration_probation_seconds' => (int) env('REGISTRATION_PROBATION_SECONDS', 60),

];
