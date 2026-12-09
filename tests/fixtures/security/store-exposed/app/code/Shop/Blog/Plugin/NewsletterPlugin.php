<?php
namespace Shop\Blog\Plugin;

class NewsletterPlugin
{
    public function afterExecute($subject, $result)
    {
        return $result;
    }
}
