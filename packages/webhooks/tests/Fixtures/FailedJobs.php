<?php

declare(strict_types=1);

namespace Kinetis\Webhooks\Tests\Fixtures;

use Kinetis\Queue\FailedJob;
use Kinetis\Queue\FailedJobRecorderInterface;

final class FailedJobs implements FailedJobRecorderInterface
{
    /** @var list<FailedJob> */
    public array $records = [];

    public function record(FailedJob $job): string
    {
        $this->records[] = $job;

        return (string) \count($this->records);
    }
}
