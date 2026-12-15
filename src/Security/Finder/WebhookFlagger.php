<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use PhpParser\Node;

/**
 * Marks anonymous controllers and REST routes that look like webhook or payment callback
 * receivers, and those with no visible signature or secret check. A name-based heuristic:
 * it adds flags, it never removes an entry.
 */
final class WebhookFlagger implements FinderInterface
{
    private const NAME = '/webhook|callback|notif|ipn|postback|\bhook/i';

    private const SIGNATURE = '/hash_hmac|hash_equals|openssl_verify|signature|verifysig|verify(Request|Webhook|Payload)|secret/i';

    public function find(MapContext $context): array
    {
        foreach ($context->entries as $entry) {
            if ($entry->auth !== AuthLevel::ANONYMOUS || !Origin::isAudited($entry->origin)
                || !in_array($entry->type, [EntryPoint::CONTROLLER, EntryPoint::REST], true)) {
                continue;
            }
            if (preg_match(self::NAME, $entry->route . ' ' . ($entry->handlerClass ?? '')) !== 1) {
                continue;
            }
            $entry->flag('webhook');
            $info = $entry->handlerClass === null ? null : $context->classes->get($entry->handlerClass);
            if ($info === null) {
                continue;
            }
            if (!$this->checksSignature($context, $info)) {
                $entry->flag('no_signature_check');
            }
        }

        return [];
    }

    /**
     * Looks in the handler, its known parents, and the classes it takes in its constructor
     * (webhook controllers usually hand the request to a service that checks the signature).
     */
    private function checksSignature(MapContext $context, ClassInfo $info): bool
    {
        $classes = [$info];
        foreach ($context->classes->ancestors($info->name) as $ancestor) {
            $parent = $context->classes->get($ancestor);
            if ($parent !== null && $parent->isClass() && stripos($parent->name, 'Magento\\') !== 0) {
                $classes[] = $parent;
            }
        }
        foreach ($classes as $class) {
            foreach ($class->method('__construct')->params ?? [] as $param) {
                if ($param->type instanceof Node\Name) {
                    $dependency = $context->classes->get($context->di->resolve($param->type->toString())['class']);
                    if ($dependency !== null) {
                        $classes[] = $dependency;
                    }
                }
            }
        }
        foreach ($classes as $class) {
            $source = $context->files->read($class->file);
            if ($source !== null && preg_match(self::SIGNATURE, $class->source($source)) === 1) {
                return true;
            }
        }

        return false;
    }
}
