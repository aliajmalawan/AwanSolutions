<?php
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW COLUMNS FROM message_templates LIKE 'is_hidden'");
    if (!$st->fetch()) {
        $pdo->exec('ALTER TABLE message_templates ADD COLUMN is_hidden TINYINT(1) NOT NULL DEFAULT 0 AFTER components_json');
    }
};
