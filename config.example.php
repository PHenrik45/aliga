<?php
// Kun til include: direkte kald giver 404.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
// config.example.php – kopiér til config.php på serveren og udfyld.
// config.php er i .gitignore og må aldrig committes.
return [
    'db' => [
        'host'     => '127.0.0.1',
        'user'     => 'user',
        'password' => 'password',
        'database' => 'db',
        'charset'  => 'utf8mb4',
    ],

    'mail' => [
        'aktiv' => true,
        'til'   => 'info@example.dk',      // flere: 'a@x.dk, b@y.dk'
        'fra'   => 'noreply@example.dk',   // bør være en adresse på jeres eget domæne
        'emne'  => 'A-Liga: emne',
    ],

    // Synonym (bruges i koden) => faktisk tabelnavn i databasen
    'tables' => [
        'LivescoreIDs' => 'LivescoreIDs',  // bruges af aliga-results.php (Livescore-fanen)
    ],
];
