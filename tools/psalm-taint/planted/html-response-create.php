<?php

declare(strict_types=1);

use Kinetis\Http\Responses\HtmlResponse;

function plantedHtmlResponseCreate(): void
{
    HtmlResponse::create('<p>Hello ' . (string) $_GET['name'] . '</p>');
}
