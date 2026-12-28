<?php

namespace ResourceTs\Support;

use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * A parsed PHP file in which every class name is fully qualified.
 */
class SourceFile
{
    /**
     * @param  Node[]  $nodes
     */
    protected function __construct(
        public readonly array $nodes,
        protected readonly NameContext $nameContext,
    ) {}

    public static function parse(string $path): self
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse((string) file_get_contents($path)) ?? [];

        $resolver = new NameResolver;
        $nodes = (new NodeTraverser($resolver))->traverse($nodes);

        return new self($nodes, $resolver->getNameContext());
    }

    /**
     * List the fully qualified names of the classes declared in this file.
     *
     * @return string[]
     */
    public function classNames(): array
    {
        $names = [];

        foreach ((new NodeFinder)->findInstanceOf($this->nodes, Node\Stmt\Class_::class) as $class) {
            if ($class->namespacedName !== null) {
                $names[] = $class->namespacedName->toString();
            }
        }

        return $names;
    }

    /**
     * Resolve a class name as written in this file, e.g. in a docblock.
     */
    public function resolveClassName(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        return $this->nameContext->getResolvedClassName(new Node\Name($name))->toString();
    }
}
