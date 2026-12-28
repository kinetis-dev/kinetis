<?php

declare(strict_types=1);

namespace Kinetis\McpProtocol;

/**
 * How the user answered an elicitation: they submitted it (`Accept`),
 * explicitly refused it (`Decline`), or dismissed it without choosing
 * (`Cancel`).
 */
enum ElicitationAction: string
{
    case Accept = 'accept';
    case Decline = 'decline';
    case Cancel = 'cancel';
}
