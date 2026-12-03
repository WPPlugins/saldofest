<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Visitor\Factory;

use Saldofest\Vendor\JMS\Serializer\Visitor\DeserializationVisitorInterface;
/**
 * @author Asmir Mustafic <goetas@gmail.com>
 */
interface DeserializationVisitorFactory
{
    public function getVisitor(): DeserializationVisitorInterface;
}
