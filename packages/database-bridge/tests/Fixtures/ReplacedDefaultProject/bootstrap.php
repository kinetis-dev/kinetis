<?php

declare(strict_types=1);

use Kinetis\Container\AppScope;
use Kinetis\DatabaseBridge\Tests\Fixtures\RowsMysqlLink;

/**
 * An application bootstrap.php replacing the default connection.
 */
return static function (AppScope $app): void {
    $app->instance('db.default', new RowsMysqlLink());
};
