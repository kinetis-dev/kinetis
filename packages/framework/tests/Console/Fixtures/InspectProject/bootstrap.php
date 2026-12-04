<?php

declare(strict_types=1);

// app:inspect compiles discovery only; the bootstrap chain never runs.
throw new LogicException('The application bootstrap ran.');
