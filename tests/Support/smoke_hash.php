<?php
// Sinh lại hash đúng cho password của smoke fixture.
$hash = password_hash('SmokePass1!', PASSWORD_BCRYPT, ['cost' => 4]);
echo $hash, "\n";
echo 'verify=', var_export(password_verify('SmokePass1!', $hash), true), "\n";