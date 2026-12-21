<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/test_bootstrap.php';
$db=Database::pdo();
$db->exec(file_get_contents(__DIR__.'/bot_accounts.sql'));
$db->prepare('UPDATE dbo.SendMail_Branches SET database_name=?,password_cipher=? WHERE id=1')
    ->execute([getenv('SENDMAILS_TEST_DATABASE'),SecretBox::encrypt('fixture')]);
