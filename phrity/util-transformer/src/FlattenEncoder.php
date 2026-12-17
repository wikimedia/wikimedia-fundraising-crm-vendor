<?php

namespace Phrity\Util\Transformer;

use JsonException;

class FlattenEncoder implements TransformerInterface
{
    private string $separator;
    private TransformerInterface $transformer;
    private BasicTypeConverter $converter;

    public function __construct(
        string $separator,
        TransformerInterface|null $transformer = null,
    ) {
        $this->separator = $separator;
        $this->converter = new BasicTypeConverter();
        $this->transformer = $transformer ?? $this->converter;
    }

    public function canTransform(mixed $subject, string|null $type = null): bool
    {
        return in_array($type, [null, Type::ARRAY]);
    }

    public function transform(mixed $subject, string|null $type = null): mixed
    {
        $subjectType = get_debug_type($subject);
        if (!$this->canTransform($subject, $type)) {
            throw new TransformerException("Flattening to '{$type}' is not supported.");
        }
        if (empty($this->separator)) {
            return $subject;
        }
        return $this->resolve($subject);
    }

    private function resolve(mixed $subject): mixed
    {
        if ($this->transformer->canTransform($subject)) {
            $subject = $this->transformer->transform($subject);
        }
        if (is_object($subject)) {
            $subject = $this->converter->transform($subject, Type::ARRAY);
        }
        if (is_scalar($subject)) {
            return $subject;
        }
        $result = [];
        foreach ($subject as $key => $value) {
            if (is_scalar($value)) {
                $result[$key] = $value;
                continue;
            }
            foreach ($this->resolve($value) as $rkey => $rvalue) {
                $result["{$key}{$this->separator}{$rkey}"] = $rvalue;
            }
        }
        return $result;
    }
}
