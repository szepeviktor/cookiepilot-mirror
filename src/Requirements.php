<?php

declare(strict_types=1);

namespace CookiePilot\WordPress;

final class Requirements
{
    private bool $met = true;

    public function php(string $minVersion): self
    {
        $this->met = $this->met && version_compare(PHP_VERSION, $minVersion, '>=');
        return $this;
    }

    public function wp(string $minVersion): self
    {
        $this->met = $this->met && version_compare(get_bloginfo('version'), $minVersion, '>=');
        return $this;
    }

    public function met(): bool
    {
        return $this->met;
    }
}
