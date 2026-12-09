<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Php;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\Return_;

/**
 * Reads the module list from app/etc/config.php by parsing it. The file is never included,
 * because the tool does not execute code from the repo under test.
 */
final class ConfigPhpReader
{
    /**
     * @return array<string, bool>|null module name => enabled, or null when the file cannot be read
     */
    public static function modules(?string $content): ?array
    {
        if ($content === null) {
            return null;
        }
        $stmts = Parser::parse($content);
        if ($stmts === null) {
            return null;
        }
        foreach ($stmts as $stmt) {
            if (!$stmt instanceof Return_ || !$stmt->expr instanceof Array_) {
                continue;
            }
            foreach ($stmt->expr->items as $item) {
                if (!$item->key instanceof Node\Scalar\String_ || $item->key->value !== 'modules' || !$item->value instanceof Array_) {
                    continue;
                }
                $out = [];
                foreach ($item->value->items as $module) {
                    if (!$module->key instanceof Node\Scalar\String_) {
                        continue;
                    }
                    $value = $module->value;
                    $out[$module->key->value] = match (true) {
                        $value instanceof Node\Scalar\Int_ => $value->value !== 0,
                        $value instanceof Node\Expr\ConstFetch => strtolower($value->name->toString()) === 'true',
                        default => true,
                    };
                }

                return $out;
            }
        }

        return null;
    }
}
