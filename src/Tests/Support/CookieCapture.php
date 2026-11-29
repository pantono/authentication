<?php

namespace Pantono\Authentication;

function setcookie(string $name, string $value = '', mixed ...$options): bool
{
    $GLOBALS['authentication_test_cookies'][] = [$name, $value, $options];
    return true;
}