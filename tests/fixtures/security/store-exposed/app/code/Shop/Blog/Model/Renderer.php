<?php
namespace Shop\Blog\Model;

use Magento\Cms\Model\Template\FilterProvider;

class Renderer
{
    public function __construct(private FilterProvider $filterProvider)
    {
    }

    public function render(string $content): string
    {
        return $this->filterProvider->getPageFilter()->filter($content);
    }
}
