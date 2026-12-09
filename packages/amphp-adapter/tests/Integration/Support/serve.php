<?php

declare(strict_types=1);

// bin/kinetis-amphp against the project root the test names, which the
// real entrypoint derives from Composer's bin proxy instead.

require __DIR__ . '/../../../vendor/autoload.php';

use Kinetis\AmphpAdapter\AmphpServer;

putenv('KINETIS_RUNTIME=amphp');
$_ENV['KINETIS_RUNTIME'] = 'amphp';
$_SERVER['KINETIS_RUNTIME'] = 'amphp';

exit(AmphpServer::run((string) getenv('KINETIS_TEST_PROJECT_ROOT')));
