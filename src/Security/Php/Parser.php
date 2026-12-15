<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Php;

use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser as PhpParser;
use PhpParser\ParserFactory;

/** One shared PHP parser with names resolved to fully qualified form. */
final class Parser
{
    private static ?PhpParser $parser = null;

    /**
     * @return list<Stmt>|null null when the code does not parse
     */
    public static function parse(string $code): ?array
    {
        self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        try {
            $stmts = self::$parser->parse($code);
        } catch (\PhpParser\Error) {
            return null;
        }
        if ($stmts === null) {
            return null;
        }
        $traverser = new NodeTraverser(new NameResolver());

        /** @var list<Stmt> */
        return $traverser->traverse($stmts);
    }
}
