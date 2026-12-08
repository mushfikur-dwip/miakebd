<?php

namespace Tests\Unit;

use App\Rules\ValidJsonOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValidJsonOrderTest extends TestCase
{
    #[DataProvider('invalidProducts')]
    public function test_products_must_be_a_nonempty_list_of_objects(mixed $value): void
    {
        $this->assertFalse((new ValidJsonOrder)->passes('products', $value));
    }

    public static function invalidProducts(): array
    {
        return [
            'invalid json' => ['{'],
            'null' => ['null'],
            'number' => ['42'],
            'boolean' => ['true'],
            'string' => ['"products"'],
            'object' => ['{"product_id": 1}'],
            'empty list' => ['[]'],
            'scalar line' => ['[1]'],
            'null line' => ['[null]'],
            'array line' => ['[[1]]'],
            'non string input' => [[['product_id' => 1]]],
        ];
    }

    public function test_a_list_of_product_objects_is_valid(): void
    {
        $this->assertTrue((new ValidJsonOrder)->passes('products', '[{"product_id":1,"quantity":2}]'));
    }
}
