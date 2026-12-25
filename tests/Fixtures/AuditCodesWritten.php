<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every action code the product passes to the Audit service, read from its source: the first argument
 * of record(), recordOrFail() and recordInTransaction(), as a literal, a constant, or each branch of a
 * `match` or a ternary. A code handed on through a parameter is followed to the callers of that
 * method, and one held in a local variable to what the method assigns to it.
 *
 * What cannot be read this way (a code glued together from parts) is in $unread, for the test to refuse
 * unless it names the codes itself: a code the scan misses must never pass as one it has seen.
 */
final class AuditCodesWritten
{
    private const array WRITES = ['record', 'recordOrFail', 'recordInTransaction'];

    private const array SERVICE = ['App\Modules\Audit\Facades\Audit', 'App\Modules\Audit\AuditService'];

    /** @var array<string, string> code => where it is first written */
    public array $codes = [];

    /** @var array<string, string> "file: source of the argument" => line */
    public array $unread = [];

    private NodeFinder $find;

    /** @var array<string, list<Node>> file => its statements, names resolved */
    private array $files = [];

    /** @var array<string, true> the methods whose callers have been followed */
    private array $followed = [];

    public function __construct(private readonly string $root)
    {
        $this->find = new NodeFinder;
        $parser = (new ParserFactory)->createForHostVersion();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with((string) $file, '.php') && ! str_ends_with((string) $file, '.blade.php')) {
                $this->parse($parser, (string) $file);
            }
        }
        foreach (glob($root.'/routes/*.php') ?: [] as $file) {
            $this->parse($parser, $file);
        }
        $this->follow(self::SERVICE, self::WRITES, 0, 'action');
    }

    private function parse(Parser $parser, string $file): void
    {
        $source = (string) file_get_contents($file);
        // a file with neither a writer nor a name for one has nothing to read
        if (stripos($source, 'audit') === false) {
            return;
        }
        $traverser = new NodeTraverser(new NameResolver);
        $this->files[substr($file, strlen($this->root) + 1)] = $traverser->traverse($parser->parse($source) ?? []);
    }

    /**
     * Reads the code argument of every call of these methods.
     *
     * @param  list<string>  $classes
     * @param  list<string>  $methods
     */
    private function follow(array $classes, array $methods, int $position, string $name): void
    {
        foreach ($this->files as $file => $statements) {
            foreach ($this->scopes($statements) as [$class, $function, $calls]) {
                foreach ($calls as $call) {
                    if (! $call->name instanceof Node\Identifier || ! in_array($call->name->toString(), $methods, true)
                        || array_intersect($this->receivers($call, $class, $function), $classes) === []) {
                        continue;
                    }
                    $argument = null;
                    foreach ($call->args as $i => $arg) {
                        if ($arg instanceof Node\Arg && ($arg->name === null ? $i === $position : $arg->name->toString() === $name)) {
                            $argument = $arg->value;
                        }
                    }
                    if ($argument !== null) {
                        $this->read($argument, $file, $class, $function);
                    }
                }
            }
        }
    }

    private function read(Expr $code, string $file, ?Node\Stmt\Class_ $class, ?Node\FunctionLike $function): void
    {
        if ($code instanceof Node\Scalar\String_) {
            $this->codes[$code->value] ??= $file.':'.$code->getStartLine();
        } elseif ($code instanceof Expr\ClassConstFetch && $code->class instanceof Node\Name && $code->name instanceof Node\Identifier) {
            $of = in_array($code->class->toString(), ['self', 'static'], true) ? $this->name($class) : $code->class->toString();
            $this->codes[(string) constant($of.'::'.$code->name->toString())] ??= $file.':'.$code->getStartLine();
        } elseif ($code instanceof Expr\Ternary && $code->if !== null) {
            $this->read($code->if, $file, $class, $function);
            $this->read($code->else, $file, $class, $function);
        } elseif ($code instanceof Expr\Match_) {
            foreach ($code->arms as $arm) {
                $this->read($arm->body, $file, $class, $function);
            }
        } elseif ($code instanceof Expr\Variable && is_string($code->name) && $function !== null) {
            $this->readVariable($code->name, $code, $file, $class, $function);
        } else {
            $this->unread[$file.': '.(new Standard)->prettyPrintExpr($code)] = (string) $code->getStartLine();
        }
    }

    private function readVariable(string $name, Expr $code, string $file, ?Node\Stmt\Class_ $class, Node\FunctionLike $function): void
    {
        foreach ($function->getParams() as $position => $param) {
            if ($param->var instanceof Expr\Variable && $param->var->name === $name && $function instanceof Node\Stmt\ClassMethod) {
                $of = $this->name($class);
                $method = $function->name->toString();
                // the writers' own parameter is where the reading began
                if (! in_array($of, self::SERVICE, true) && ! isset($this->followed[$of.'::'.$method])) {
                    $this->followed[$of.'::'.$method] = true;
                    $this->follow([$of], [$method], $position, $name);
                }

                return;
            }
        }
        $given = $this->find->find($function->getStmts() ?? [], fn (Node $n): bool => $n instanceof Expr\Assign && $n->var instanceof Expr\Variable && $n->var->name === $name);
        foreach ($given as $assign) {
            /** @var Expr\Assign $assign */
            $this->read($assign->expr, $file, $class, $function);
        }
        if ($given === []) {
            $this->unread[$file.': $'.$name] = (string) $code->getStartLine();
        }
    }

    /**
     * The calls of a file, each with the class and the method around it.
     *
     * @param  list<Node>  $statements
     * @return list<array{0: Node\Stmt\Class_|null, 1: Node\FunctionLike|null, 2: list<Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall>}>
     */
    private function scopes(array $statements): array
    {
        $isCall = fn (Node $n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\NullsafeMethodCall;
        $scopes = [];
        $seen = [];
        foreach ($this->find->findInstanceOf($statements, Node\Stmt\ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                $calls = $this->find->find($method->getStmts() ?? [], $isCall);
                foreach ($calls as $call) {
                    $seen[spl_object_id($call)] = true;
                }
                $scopes[] = [$class instanceof Node\Stmt\Class_ ? $class : null, $method, $calls];
            }
        }
        $scopes[] = [null, null, array_values(array_filter($this->find->find($statements, $isCall), fn (Node $n): bool => ! isset($seen[spl_object_id($n)])))];

        return $scopes;
    }

    /**
     * The classes the call may be made on: the one named, the class around it, or the declared type of the
     * property, parameter or resolved service it is made on.
     *
     * @return list<string>
     */
    private function receivers(Expr\MethodCall|Expr\StaticCall|Expr\NullsafeMethodCall $call, ?Node\Stmt\Class_ $class, ?Node\FunctionLike $function): array
    {
        $on = $call instanceof Expr\StaticCall ? $call->class : $call->var;
        if ($on instanceof Node\Name) {
            return [in_array($on->toString(), ['self', 'static'], true) ? $this->name($class) : $on->toString()];
        }
        if ($on instanceof Expr\Variable && $on->name === 'this') {
            return [$this->name($class)];
        }
        if ($on instanceof Expr\New_ && $on->class instanceof Node\Name) {
            return [$on->class->toString()];
        }
        if ($on instanceof Expr\FuncCall) {
            $service = $on->args[0] ?? null;

            return $service instanceof Node\Arg && $service->value instanceof Expr\ClassConstFetch && $service->value->class instanceof Node\Name
                ? [$service->value->class->toString()] : [];
        }
        $typed = [];
        if ($on instanceof Expr\PropertyFetch && $on->name instanceof Node\Identifier && $class !== null) {
            foreach ($class->getProperties() as $property) {
                foreach ($property->props as $one) {
                    $typed[$one->name->toString()] = $property->type;
                }
            }
            foreach ($class->getMethod('__construct')?->getParams() ?? [] as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name) && $param->flags !== 0) {
                    $typed[$param->var->name] = $param->type;
                }
            }

            return $this->types($typed[$on->name->toString()] ?? null);
        }
        if ($on instanceof Expr\Variable && $function !== null) {
            foreach ($function->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && $param->var->name === $on->name) {
                    return $this->types($param->type);
                }
            }
            $given = $this->find->findFirst($function->getStmts() ?? [], fn (Node $n): bool => $n instanceof Expr\Assign && $n->var instanceof Expr\Variable && $n->var->name === $on->name);
            if ($given instanceof Expr\Assign && ($given->expr instanceof Expr\New_ || $given->expr instanceof Expr\FuncCall)) {
                return $this->receivers(new Expr\MethodCall($given->expr, 'x'), $class, $function);
            }
        }

        return [];
    }

    /** @return list<string> */
    private function types(?Node $type): array
    {
        return match (true) {
            $type instanceof Node\Name => [$type->toString()],
            $type instanceof Node\NullableType => $this->types($type->type),
            $type instanceof Node\UnionType => array_merge(...array_map($this->types(...), $type->types)),
            default => [],
        };
    }

    private function name(?Node\Stmt\Class_ $class): string
    {
        return (string) $class?->namespacedName?->toString();
    }
}
