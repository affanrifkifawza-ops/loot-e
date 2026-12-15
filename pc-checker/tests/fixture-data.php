<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
function testCheckerCatalog(): array
{
    $data = [];
    foreach (['hardware', 'listings', 'cart'] as $name) {
        $data[$name] = json_decode(file_get_contents(__DIR__ . "/../fixtures/$name.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    $data['cart'] = array_filter($data['cart'], static fn($qty) => is_int($qty) && $qty > 0);
    $data['listings'] = array_intersect_key($data['listings'], $data['cart']);
    return $data;
}

