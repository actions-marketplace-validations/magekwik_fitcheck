<?php
namespace Flag\Bad\Plugin;

/** Runs on every storefront page's HTML. */
class RewriteImages
{
    public function afterGetOutput($subject, string $html): string
    {
        return $html;
    }
}
