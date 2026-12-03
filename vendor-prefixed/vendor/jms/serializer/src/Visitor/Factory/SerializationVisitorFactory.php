<?php

declare (strict_types=1);
namespace Saldofest\Vendor\JMS\Serializer\Visitor\Factory;

use Saldofest\Vendor\JMS\Serializer\Visitor\SerializationVisitorInterface;
/**
 * @author Asmir Mustafic <goetas@gmail.com>
 */
interface SerializationVisitorFactory
{
    public function getVisitor(): SerializationVisitorInterface;
}
