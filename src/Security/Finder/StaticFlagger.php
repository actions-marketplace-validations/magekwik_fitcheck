<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use Magekwik\FitCheck\Security\Xml;
use Magekwik\FitCheck\Support\Json;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Flags from data/security/flag-rules.json, found without a model:
 *
 *   state_change_on_get  a controller that accepts GET and changes data, with no form key check
 *                        (admin_state_change_on_get for an admin controller)
 *   auth_off_by_default  an access check that runs only when a setting is on, and the setting is off by default
 *   unfiltered_read      an anonymous read with no visible status, active, published or store filter
 *   discloses_platform   an anonymous REST or GraphQL handler that reads the Magento or module version
 *   tls_verify_off       a path from the entry point switches off TLS certificate checks
 *   forwards_request     an anonymous request body is sent on to another server with no signature check
 *   path_from_url        an anonymous path turns a URL into a file path with no check it stays in its folder
 *   no_owner_check       a private record (order, cart, address...) is loaded by a request ID with no owner check
 *
 * Heuristics: each adds a flag for a person to check, none removes an entry. Runs after the
 * route finders.
 */
final class StaticFlagger implements FinderInterface
{
    public function find(MapContext $context): array
    {
        foreach ($context->entries as $entry) {
            if (!Origin::isAudited($entry->origin) || !$entry->resolved || $entry->handlerClass === null) {
                continue;
            }
            $info = $context->classes->get($entry->handlerClass);
            if ($info === null) {
                continue;
            }
            if (in_array($entry->type, [EntryPoint::CONTROLLER, EntryPoint::ADMIN_CONTROLLER], true)) {
                $this->stateChangeOnGet($context, $entry, $info);
            }
            $this->tlsVerifyOff($context, $entry, $info);
            $requestTypes = [EntryPoint::CONTROLLER, EntryPoint::ROUTER, EntryPoint::REST, EntryPoint::GRAPHQL];
            if (in_array($entry->auth, [AuthLevel::ANONYMOUS, AuthLevel::CUSTOMER], true) && in_array($entry->type, $requestTypes, true)) {
                $this->noOwnerCheck($context, $entry, $info);
            }
            if ($entry->auth === AuthLevel::ANONYMOUS && in_array($entry->type, [...$requestTypes, EntryPoint::PLUGIN], true)) {
                $this->pathFromUrl($context, $entry, $info);
            }
            if ($entry->auth !== AuthLevel::ANONYMOUS || !in_array($entry->type, $requestTypes, true)) {
                continue;
            }
            $this->authOffByDefault($context, $entry, $info);
            $this->unfilteredRead($context, $entry, $info);
            $this->disclosesPlatform($context, $entry, $info);
            $this->forwardsRequest($context, $entry, $info);
        }

        return [];
    }

    private function stateChangeOnGet(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $method = (string) $entry->httpMethod;
        if ($method !== 'ANY' && !in_array('GET', explode('|', $method), true)) {
            return;
        }
        $rule = $context->rule('state_change_on_get');
        $prefixes = Json::stringList($rule['call_prefixes'] ?? null);
        $evidence = (string) Json::string($rule['form_key_evidence'] ?? null);
        $ignore = array_map('strtolower', Json::stringList($rule['ignore_calls'] ?? null));
        $found = [];
        foreach ($this->own($context, $info) as $class) {
            if ($evidence !== '' && self::matches($evidence, $this->source($context, $class))) {
                return;
            }
            foreach (self::callNames($class->node) as $name) {
                if (in_array(strtolower($name), $ignore, true)) {
                    continue;
                }
                foreach ($prefixes as $prefix) {
                    if (self::startsWithWord($name, $prefix)) {
                        $found[$name] = true;
                    }
                }
            }
        }
        if ($found !== []) {
            $entry->flag($entry->type === EntryPoint::ADMIN_CONTROLLER ? 'admin_state_change_on_get' : 'state_change_on_get');
            $entry->extra['state_change_calls'] = array_keys($found);
        }
    }

    private function authOffByDefault(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $method = $entry->handlerMethod === null ? null : $info->method($entry->handlerMethod);
        if ($method === null || $method->stmts === null) {
            return;
        }
        $rule = $context->rule('auth_off_by_default');
        $evidence = (string) Json::string($rule['check_evidence'] ?? null);
        $configCalls = array_map('strtolower', Json::stringList($rule['config_calls'] ?? null));
        $source = (string) $context->files->read($info->file);
        $finder = new NodeFinder();
        foreach ($method->stmts as $index => $if) {
            if (!$if instanceof Node\Stmt\If_ || !self::doesWorkAfter(array_slice($method->stmts, $index + 1))) {
                continue;
            }
            $call = self::positiveCall($if->cond);
            if ($call === null || $evidence === '' || !self::matches($evidence, self::lines($source, $if))) {
                continue;
            }
            $exits = $finder->findFirst($if->stmts, static fn(Node $n): bool => $n instanceof Node\Stmt\Return_ || $n instanceof Node\Expr\Throw_);
            if ($exits === null || !$call->name instanceof Node\Identifier) {
                continue;
            }
            $holder = $this->propertyClass($context, $info, $call->var);
            $settingMethod = $holder?->method($call->name->toString());
            if ($holder === null || $settingMethod === null) {
                continue;
            }
            $path = $this->configPath($holder, $settingMethod, $configCalls);
            if ($path === null) {
                continue;
            }
            $default = $this->configDefault($context, [$entry->handlerClass, $holder->name], $path);
            if ($default === null || in_array(trim($default), ['', '0', 'false'], true)) {
                $entry->flag('auth_off_by_default');
                $entry->extra['setting'] = $path;
                $entry->extra['setting_default'] = $default;

                return;
            }
        }
    }

    /**
     * True when statements after the check do the work. When the whole action sits inside the if,
     * a setting that is off switches the action off too, not just the check.
     *
     * @param array<Node\Stmt> $after
     */
    private static function doesWorkAfter(array $after): bool
    {
        foreach ($after as $stmt) {
            if (!$stmt instanceof Node\Stmt\Return_ || ($stmt->expr !== null && !$stmt->expr instanceof Node\Expr\ConstFetch && !$stmt->expr instanceof Node\Scalar)) {
                return true;
            }
        }

        return false;
    }

    private function unfilteredRead(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $rule = $context->rule('unfiltered_read');
        $reads = Json::stringList($rule['read_calls'] ?? null);
        if ($entry->type === EntryPoint::REST) {
            $service = (string) Json::string($entry->extra['service'] ?? null);
            $servicePattern = (string) Json::string($rule['rest_service'] ?? null);
            $isRead = $entry->httpMethod === 'GET' && $servicePattern !== '' && self::matches($servicePattern, $service)
                && in_array(strtolower((string) $entry->handlerMethod), array_map('strtolower', [...$reads, 'get']), true);
        } else {
            $isRead = $entry->type === EntryPoint::GRAPHQL && str_starts_with($entry->route, 'query ') && $info->calls(...$reads);
        }
        if (!$isRead) {
            return;
        }
        $patterns = Json::stringList($rule['evidence'] ?? null);
        $source = $this->reachedSource($context, $info, (string) $entry->handlerMethod, 3);
        foreach ($patterns as $pattern) {
            if (self::matches($pattern, $source)) {
                return;
            }
        }
        $targets = array_map('strtolower', array_filter([$entry->handlerClass, Json::string($entry->extra['service'] ?? null), Json::string($entry->extra['resolver'] ?? null)], 'is_string'));
        foreach ($context->di->plugins() as $plugin) {
            if ($plugin['area'] !== 'adminhtml' && in_array(strtolower($plugin['target']), $targets, true)) {
                return;
            }
        }
        $entry->flag('unfiltered_read');
    }

    private function disclosesPlatform(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        if (!in_array($entry->type, [EntryPoint::REST, EntryPoint::GRAPHQL], true)) {
            return;
        }
        $rule = $context->rule('discloses_platform');
        $names = (string) Json::string($rule['class_names'] ?? null);
        $calls = Json::stringList($rule['calls'] ?? null);
        foreach ($this->own($context, $info) as $class) {
            if (($names !== '' && $class->refersTo('~' . $names . '~i')) || ($calls !== [] && $class->calls(...$calls))) {
                $entry->flag('discloses_platform');

                return;
            }
        }
    }

    private function tlsVerifyOff(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $rule = $context->rule('tls_verify_off');
        $source = $this->reached($context, $entry, $info, $rule);
        foreach (Json::stringList($rule['patterns'] ?? null) as $pattern) {
            if (self::matches($pattern, $source)) {
                $entry->flag('tls_verify_off');

                return;
            }
        }
    }

    private function forwardsRequest(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        if (!in_array($entry->type, [EntryPoint::CONTROLLER, EntryPoint::REST], true)) {
            return;
        }
        $rule = $context->rule('forwards_request');
        $handler = $this->reachedSource($context, $info, (string) $entry->handlerMethod, 0);
        if (!self::matches((string) Json::string($rule['whole_request'] ?? null), $handler)) {
            return;
        }
        $source = $this->reached($context, $entry, $info, $rule);
        if (self::matches((string) Json::string($rule['outgoing'] ?? null), $source)
            && !self::matches((string) Json::string($rule['signature_evidence'] ?? null), $source)) {
            $entry->flag('forwards_request');
        }
    }

    private function pathFromUrl(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $rule = $context->rule('path_from_url');
        $source = $this->reached($context, $entry, $info, $rule);
        if (self::matches((string) Json::string($rule['guard_evidence'] ?? null), $source)) {
            return;
        }
        foreach (Json::stringList($rule['patterns'] ?? null) as $pattern) {
            if (self::matches($pattern, $source)) {
                $entry->flag('path_from_url');

                return;
            }
        }
    }

    private function noOwnerCheck(MapContext $context, EntryPoint $entry, ClassInfo $info): void
    {
        $rule = $context->rule('no_owner_check');
        if ($entry->type === EntryPoint::CONTROLLER || $entry->type === EntryPoint::ROUTER) {
            $handler = $this->reachedSource($context, $info, (string) $entry->handlerMethod, 1);
            if (!self::matches((string) Json::string($rule['request_read'] ?? null), $handler)) {
                return;
            }
        }
        $source = $this->reached($context, $entry, $info, $rule);
        $lookup = $this->requestLookup($rule, $source, $entry);
        if ($lookup === null) {
            return;
        }
        foreach (Json::stringList($rule['owner_evidence'] ?? null) as $pattern) {
            if (self::matches($pattern, $source)) {
                return;
            }
        }
        $entry->flag('no_owner_check');
        $entry->extra['owner_lookup'] = $lookup;
    }

    /**
     * The first lookup whose ID can come from the caller, as written in the source, or null. An ID
     * in a variable is skipped when every assignment to it reads the session or the logged-in user,
     * or when webapi.xml forces it from the token; a lookup that also passes a customer or owner ID
     * is owner-scoped.
     *
     * @param array<string, mixed> $rule
     */
    private function requestLookup(array $rule, string $source, EntryPoint $entry): ?string
    {
        $safeOrigin = (string) Json::string($rule['safe_origin'] ?? null);
        $ownerArgument = (string) Json::string($rule['owner_argument'] ?? null);
        $requestRead = (string) Json::string($rule['request_read'] ?? null);
        $forced = array_values(array_map('strtolower', array_filter((array) ($entry->extra['forced_params'] ?? []), 'is_string')));
        foreach (Json::stringList($rule['lookups'] ?? null) as $pattern) {
            if (preg_match_all('~' . $pattern . '~i', $source, $found, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($found[0] as [$text, $offset]) {
                $call = substr($source, (int) $offset, strlen($text) + 160);
                $call = substr($call, 0, (int) (strpos($call, ';') ?: strlen($call)));
                if ($ownerArgument !== '' && self::matches($ownerArgument, $call)) {
                    continue;
                }
                if (preg_match('~\(\s*(?:\(int\)\s*)?\$(\w+)\s*[,)]~', $text, $var) === 1
                    && $this->safeVariable($var[1], $source, $forced, $safeOrigin, $requestRead)) {
                    continue;
                }

                return trim((string) preg_replace('/\s+/', ' ', $text));
            }
        }

        return null;
    }

    /**
     * @param list<string> $forced
     */
    private function safeVariable(string $name, string $source, array $forced, string $safeOrigin, string $requestRead): bool
    {
        if (in_array(strtolower($name), $forced, true)) {
            return true;
        }
        if (preg_match_all('~\$' . $name . '\s*=(?!=)\s*([^;]+);~', $source, $assigned) < 1) {
            return false;
        }
        foreach ($assigned[1] as $value) {
            if (self::matches($requestRead, $value) || !self::matches($safeOrigin, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Source reached from the entry point's handler, to the rule's depth.
     *
     * @param array<string, mixed> $rule
     */
    private function reached(MapContext $context, EntryPoint $entry, ClassInfo $info, array $rule): string
    {
        $depth = $rule['depth'] ?? 3;

        return $this->reachedSource($context, $info, (string) $entry->handlerMethod, is_int($depth) ? $depth : 3);
    }

    /**
     * The class and its parents in the project files, stopping at Magento's own classes.
     *
     * @return list<ClassInfo>
     */
    private function own(MapContext $context, ClassInfo $info): array
    {
        $out = [];
        $current = $info;
        for ($depth = 0; $current !== null && $depth < 10 && stripos($current->name, 'Magento\\') !== 0; ++$depth) {
            $out[] = $current;
            $current = $current->parent === null ? null : $context->classes->get($current->parent);
        }

        return $out;
    }

    /**
     * Source of the method and of the methods it reaches through $this->method() and
     * $this->property->method(), up to the given depth, in the project files only.
     *
     * @param array<string, true> $seen
     */
    private function reachedSource(MapContext $context, ClassInfo $info, string $method, int $depth, array &$seen = []): string
    {
        $owner = $context->classes->findMethod($info->name, $method);
        $node = $owner?->method($method);
        $key = strtolower(($owner->name ?? '') . '::' . $method);
        if ($owner === null || $node === null || isset($seen[$key])) {
            return '';
        }
        $seen[$key] = true;
        $file = (string) $context->files->read($owner->file);
        $out = self::lines($file, $node);
        // The constructor runs whenever the class is used, so what it sets up is on the path too.
        $constructor = $owner->method('__construct');
        $constructorKey = strtolower($owner->name . '::__construct');
        if ($constructor !== null && !isset($seen[$constructorKey])) {
            $seen[$constructorKey] = true;
            $out .= "\n" . self::lines($file, $constructor);
        }
        if ($depth <= 0) {
            return $out;
        }
        foreach ((new NodeFinder())->findInstanceOf($node->stmts ?? [], Node\Expr\MethodCall::class) as $call) {
            if (!$call->name instanceof Node\Identifier) {
                continue;
            }
            $target = $call->var instanceof Node\Expr\Variable && $call->var->name === 'this' ? $info : $this->propertyClass($context, $info, $call->var);
            if ($target !== null) {
                $out .= "\n" . $this->reachedSource($context, $target, $call->name->toString(), $depth - 1, $seen);
            }
        }

        return $out;
    }

    /** The class of "$this->property" in an expression, from the property type or the constructor. */
    private function propertyClass(MapContext $context, ClassInfo $info, Node\Expr $expr): ?ClassInfo
    {
        if (!$expr instanceof Node\Expr\PropertyFetch || !$expr->var instanceof Node\Expr\Variable || $expr->var->name !== 'this' || !$expr->name instanceof Node\Identifier) {
            return null;
        }
        $property = $expr->name->toString();
        foreach ($this->own($context, $info) as $class) {
            $type = null;
            foreach ((new NodeFinder())->findInstanceOf($class->node, Node\Stmt\Property::class) as $declaration) {
                foreach ($declaration->props as $prop) {
                    if ($prop->name->toString() === $property && $declaration->type instanceof Node\Name) {
                        $type = $declaration->type->toString();
                    }
                }
            }
            foreach ($class->method('__construct')->params ?? [] as $param) {
                if ($type === null && $param->var instanceof Node\Expr\Variable && $param->var->name === $property && $param->type instanceof Node\Name) {
                    $type = $param->type->toString();
                }
            }
            if ($type !== null) {
                return $context->classes->get($context->di->resolve($type)['class']);
            }
        }

        return null;
    }

    /**
     * The config path the setting method reads: the first argument of isSetFlag() or getValue(),
     * as a string or a constant of the same class.
     *
     * @param list<string> $configCalls lower-cased
     */
    private function configPath(ClassInfo $holder, Node\Stmt\ClassMethod $method, array $configCalls): ?string
    {
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Node\Expr\MethodCall::class) as $call) {
            if (!$call->name instanceof Node\Identifier || !in_array($call->name->toLowerString(), $configCalls, true)) {
                continue;
            }
            $arg = $call->getArgs()[0]->value ?? null;
            if ($arg instanceof Node\Scalar\String_) {
                return $arg->value;
            }
            if ($arg instanceof Node\Expr\ClassConstFetch && $arg->name instanceof Node\Identifier) {
                foreach ((new NodeFinder())->findInstanceOf($holder->node, Node\Const_::class) as $const) {
                    if ($const->name->toString() === $arg->name->toString() && $const->value instanceof Node\Scalar\String_) {
                        return $const->value->value;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The default of a config path from etc/config.xml of the modules of the given classes, or
     * null when none sets it.
     *
     * @param list<?string> $classes
     */
    private function configDefault(MapContext $context, array $classes, string $path): ?string
    {
        foreach (array_unique(array_filter($classes, 'is_string')) as $class) {
            $module = $context->moduleOfClass($class);
            $doc = $module === null ? null : Xml::load($context->files->read($module->path . '/etc/config.xml'));
            if ($doc === null) {
                continue;
            }
            $node = $doc->documentElement;
            foreach (['default', ...explode('/', $path)] as $segment) {
                $next = null;
                foreach ($node === null ? [] : Xml::children($node, $segment) as $child) {
                    $next = $child;
                }
                $node = $next;
            }
            if ($node !== null) {
                return $node->textContent;
            }
        }

        return null;
    }

    /** The method call an if() runs on, when its condition is "$this->x->y()" (alone or in an &&). */
    private static function positiveCall(Node\Expr $cond): ?Node\Expr\MethodCall
    {
        if ($cond instanceof Node\Expr\MethodCall) {
            return $cond;
        }
        if ($cond instanceof Node\Expr\BinaryOp\BooleanAnd) {
            return self::positiveCall($cond->left) ?? self::positiveCall($cond->right);
        }

        return null;
    }

    /**
     * @return list<string> names of every method called in the node
     */
    private static function callNames(Node $node): array
    {
        $out = [];
        foreach ((new NodeFinder())->find($node, static fn(Node $n): bool => $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\StaticCall) as $call) {
            if (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall || $call instanceof Node\Expr\StaticCall) && $call->name instanceof Node\Identifier) {
                $out[] = $call->name->toString();
            }
        }

        return array_values(array_unique($out));
    }

    /** "deleteRate" starts with the word "delete"; "deleted" and "cleanup" do not. */
    private static function startsWithWord(string $name, string $prefix): bool
    {
        if (stripos($name, $prefix) !== 0) {
            return false;
        }
        $next = substr($name, strlen($prefix), 1);

        return $next === '' || $next === '_' || ctype_upper($next);
    }

    private function source(MapContext $context, ClassInfo $class): string
    {
        $content = $context->files->read($class->file);

        return $content === null ? '' : $class->source($content);
    }

    private static function lines(string $source, Node $node): string
    {
        $lines = explode("\n", $source);

        return implode("\n", array_slice($lines, $node->getStartLine() - 1, $node->getEndLine() - $node->getStartLine() + 1));
    }

    private static function matches(string $pattern, string $subject): bool
    {
        return preg_match('~' . $pattern . '~i', $subject) === 1;
    }
}
