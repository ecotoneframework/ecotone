<?php

declare(strict_types=1);

namespace Ecotone\Mcp;

use Ecotone\Api\Attribute\ConsoleParameterOption;
use Ecotone\Messaging\Support\LicensingException;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpServerWithoutLicence
{
    public function serve(#[ConsoleParameterOption] ?string $singleJsonRpcMessage = null): void
    {
        throw LicensingException::create('The Ecotone MCP server (`ecotone:mcp`), which gives coding agents the message flows, catalogue, failed messages and recorded traces of this application, is available only with Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.');
    }
}
