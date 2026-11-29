<?php
namespace Board\Tests\Integration;

final class CookieJar
{
    private array $cookies = [];

    public function store(string $setCookie): void
    {
        [$pair] = explode(';', $setCookie, 2);
        [$name, $value] = array_map('trim', explode('=', $pair, 2) + [1 => '']);
        if ($value === '' || $value === 'deleted') {
            unset($this->cookies[$name]);
        } else {
            $this->cookies[$name] = $value;
        }
    }

    public function header(): string
    {
        return implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
    }
}
