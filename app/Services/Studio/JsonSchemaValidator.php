<?php

declare(strict_types=1);

namespace App\Services\Studio;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final class JsonSchemaValidator
{
    /**
     * Validate a PHP array payload against a JSON Schema array.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $schema
     * @return array{valid: bool, errors: list<string>}
     */
    public function validate(array $data, array $schema): array
    {
        $validator = new Validator();
        $schemaJson = (string) json_encode($schema);
        $dataObject = json_decode((string) json_encode($data));

        $result = $validator->validate($dataObject, $schemaJson);

        if ($result->isValid()) {
            return ['valid' => true, 'errors' => []];
        }

        $formatter = new ErrorFormatter();
        $error = $result->error();
        $formatted = $error !== null ? $formatter->formatFlat($error) : ['Schema validation failed'];

        /** @var list<string> $messages */
        $messages = array_values(array_map('strval', $formatted));

        return [
            'valid' => false,
            'errors' => $messages,
        ];
    }
}
