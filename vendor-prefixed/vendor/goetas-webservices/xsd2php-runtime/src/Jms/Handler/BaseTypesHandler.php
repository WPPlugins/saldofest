<?php

namespace Saldofest\Vendor\GoetasWebservices\Xsd\XsdToPhpRuntime\Jms\Handler;

use Saldofest\Vendor\JMS\Serializer\Context;
use Saldofest\Vendor\JMS\Serializer\GraphNavigator;
use Saldofest\Vendor\JMS\Serializer\Handler\SubscribingHandlerInterface;
use Saldofest\Vendor\JMS\Serializer\XmlDeserializationVisitor;
use Saldofest\Vendor\JMS\Serializer\XmlSerializationVisitor;
class BaseTypesHandler implements SubscribingHandlerInterface
{
    /**
     * @return array
     */
    public static function getSubscribingMethods()
    {
        return array(array('direction' => GraphNavigator::DIRECTION_SERIALIZATION, 'format' => 'xml', 'type' => 'Saldofest\Vendor\GoetasWebservices\Xsd\XsdToPhp\Jms\SimpleListOf', 'method' => 'simpleListOfToXml'), array('direction' => GraphNavigator::DIRECTION_DESERIALIZATION, 'format' => 'xml', 'type' => 'Saldofest\Vendor\GoetasWebservices\Xsd\XsdToPhp\Jms\SimpleListOf', 'method' => 'simpleListOfFromXML'), array('direction' => GraphNavigator::DIRECTION_SERIALIZATION, 'format' => 'xml', 'type' => 'Saldofest\Vendor\GoetasWebservices\Xsd\XsdToPhp\Jms\Base64Encoded', 'method' => 'base64EncodedToXml'), array('direction' => GraphNavigator::DIRECTION_DESERIALIZATION, 'format' => 'xml', 'type' => 'Saldofest\Vendor\GoetasWebservices\Xsd\XsdToPhp\Jms\Base64Encoded', 'method' => 'base64EncodedFromXml'));
    }
    public function base64EncodedToXml(XmlSerializationVisitor $visitor, $data, array $type, Context $context)
    {
        return $visitor->visitSimpleString(base64_encode($data), $type, $context);
    }
    public function base64EncodedFromXml(XmlDeserializationVisitor $visitor, $data, array $type)
    {
        $attributes = $data->attributes('xsi', \true);
        if (isset($attributes['nil'][0]) && (string) $attributes['nil'][0] === 'true') {
            return null;
        }
        return base64_decode((string) $data);
    }
    public function simpleListOfToXml(XmlSerializationVisitor $visitor, $object, array $type, Context $context)
    {
        $newType = array('name' => $type["params"][0]["name"], 'params' => array());
        $navigator = $context->getNavigator();
        $ret = array();
        foreach ($object as $v) {
            $ret[] = $navigator->accept($v, $newType, $context)->data;
        }
        return $visitor->getDocument()->createTextNode(implode(" ", $ret));
    }
    public function simpleListOfFromXml(XmlDeserializationVisitor $visitor, $node, array $type, Context $context)
    {
        $newType = array('name' => $type["params"][0]["name"], 'params' => array());
        $ret = array();
        $navigator = $context->getNavigator();
        foreach (explode(" ", (string) $node) as $v) {
            $ret[] = $navigator->accept($v, $newType, $context);
        }
        return $ret;
    }
}
