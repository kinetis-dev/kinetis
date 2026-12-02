<?php

declare(strict_types=1);

use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Migrations\Migration;

/**
 * The table kinetis/scheduler claims each slot in, so each slot is
 * claimed once and enqueued at least once — copied from the package's
 * create_kinetis_schedule_claims_table.mysql.php.stub.
 */
return new class implements Migration
{
    public function up(MysqlLink|PostgresLink $db): void
    {
        $db->execute(<<<'SQL'
            CREATE TABLE kinetis_schedule_claims (
                entry_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                slot_at DATETIME NOT NULL,
                claimed_at DATETIME NOT NULL,
                PRIMARY KEY (entry_id, slot_at)
            )
            SQL);
    }

    public function down(MysqlLink|PostgresLink $db): void
    {
        $db->execute('DROP TABLE kinetis_schedule_claims');
    }
};
