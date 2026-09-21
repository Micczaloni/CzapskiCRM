<?php
$db = new PDO('sqlite:' . $argv[1]);
foreach ($db->query('SELECT email, role, is_active FROM users ORDER BY role, email') as $r) {
    echo $r['role'] . "\t" . $r['is_active'] . "\t" . $r['email'] . "\n";
}
