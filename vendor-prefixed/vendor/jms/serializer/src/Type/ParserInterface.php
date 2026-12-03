<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Type;

/**
 * @phpstan-import-type TypeArray from Type
 */
interface ParserInterface
{
    /**
     * @return TypeArray
     */
    public function parse(string $type): array;
}
