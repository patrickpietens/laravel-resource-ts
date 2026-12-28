<?php

namespace ResourceTs\Analyzers;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use ReflectionMethod;
use ResourceTs\Contracts\TypeInferrer;
use ResourceTs\DTO\ArrayShape;
use ResourceTs\DTO\FieldDefinition;
use ResourceTs\DTO\InferredType;
use ResourceTs\Support\SourceFile;
use ResourceTs\Support\TypeName;
use ResourceTs\TypeMapper;

class StaticAnalyzer implements TypeInferrer
{
    protected const MERGE_METHODS = ['merge', 'mergeWhen', 'mergeUnless', 'attributes'];

    protected NodeFinder $nodeFinder;

    protected ModelResolver $modelResolver;

    public function __construct()
    {
        $this->nodeFinder = new NodeFinder;
        $this->modelResolver = new ModelResolver;
    }

    /**
     * @return FieldDefinition[]
     */
    public function analyze(string $resourceClass): array
    {
        return $this->analyzeShape($resourceClass)->toFields();
    }

    /**
     * Infer the fields of a resource, and whether that covers all of them.
     */
    public function analyzeShape(string $resourceClass): ArrayShape
    {
        $model = $this->modelResolver->resolve($resourceClass);

        $context = new AnalysisContext(
            resourceClass: $resourceClass,
            declaringClass: $resourceClass,
            casts: $this->modelResolver->casts($model),
            columns: $this->modelResolver->columns($model),
        );

        return $this->inferToArrayShape($resourceClass, $context);
    }

    /**
     * List what went wrong while reading the database.
     *
     * @return string[]
     */
    public function problems(): array
    {
        return $this->modelResolver->problems();
    }

    /**
     * Infer the shape returned by the toArray method a class declares or inherits.
     */
    protected function inferToArrayShape(string $class, AnalysisContext $context): ArrayShape
    {
        if (! method_exists($class, 'toArray')) {
            return ArrayShape::unknown();
        }

        $method = new ReflectionMethod($class, 'toArray');
        $declaringClass = $method->getDeclaringClass()->getName();
        $filePath = $method->getFileName();

        // Laravel's own toArray methods depend on the data, not on the code
        if ($filePath === false || str_starts_with($declaringClass, 'Illuminate\\')) {
            return ArrayShape::unknown();
        }

        $node = $this->findMethodNode(SourceFile::parse($filePath), $method);

        return $node === null
            ? ArrayShape::unknown()
            : $this->inferReturnedShape($node->stmts ?? [], $context->in($declaringClass));
    }

    /**
     * Find the node of a reflected method, which may share its file with others.
     */
    protected function findMethodNode(SourceFile $source, ReflectionMethod $method): ?Node\Stmt\ClassMethod
    {
        /** @var Node\Stmt\ClassMethod|null */
        return $this->nodeFinder->findFirst($source->nodes, function (Node $node) use ($method) {
            return $node instanceof Node\Stmt\ClassMethod
                && $node->name->toLowerString() === strtolower($method->getName())
                && $node->getStartLine() <= $method->getStartLine()
                && $node->getEndLine() === $method->getEndLine();
        });
    }

    /**
     * Collect the return statements of a function body, skipping nested functions and classes.
     *
     * @param  Node[]  $statements
     * @return Node\Stmt\Return_[]
     */
    protected function findReturns(array $statements): array
    {
        $visitor = new class extends NodeVisitorAbstract
        {
            /** @var Node\Stmt\Return_[] */
            public array $returns = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof Node\Stmt\Return_) {
                    $this->returns[] = $node;
                }

                return null;
            }
        };

        (new NodeTraverser($visitor))->traverse($statements);

        return $visitor->returns;
    }

    /**
     * Infer the combined shape of the arrays a function body returns.
     *
     * @param  Node[]  $statements
     */
    protected function inferReturnedShape(array $statements, AnalysisContext $context): ArrayShape
    {
        $shapes = [];

        foreach ($this->findReturns($statements) as $return) {
            $shapes[] = $return->expr === null
                ? ArrayShape::unknown()
                : $this->inferShape($return->expr, $context);
        }

        return $shapes === [] ? ArrayShape::unknown() : ArrayShape::union(...$shapes);
    }

    /**
     * Infer the keys and value types of an expression that produces an array.
     */
    protected function inferShape(Expr $expr, AnalysisContext $context): ArrayShape
    {
        if ($expr instanceof Expr\Array_) {
            return $this->inferArrayLiteralShape($expr, $context);
        }

        if ($expr instanceof Expr\ArrowFunction) {
            return $this->inferShape($expr->expr, $context);
        }

        if ($expr instanceof Expr\Closure) {
            return $this->inferReturnedShape($expr->stmts, $context);
        }

        if ($expr instanceof Expr\Ternary && $expr->if !== null) {
            return ArrayShape::union(
                $this->inferShape($expr->if, $context),
                $this->inferShape($expr->else, $context),
            );
        }

        // $a + $b keeps the value of $a for keys they share
        if ($expr instanceof Expr\BinaryOp\Plus) {
            return $this->overlay(
                $this->inferShape($expr->right, $context),
                $this->inferShape($expr->left, $context),
            );
        }

        if ($expr instanceof Expr\FuncCall
            && $expr->name instanceof Node\Name
            && $expr->name->toLowerString() === 'array_merge'
            && ! $expr->isFirstClassCallable()
        ) {
            $shape = new ArrayShape;

            foreach ($expr->getArgs() as $arg) {
                $shape = $this->overlay($shape, $arg->unpack ? ArrayShape::unknown() : $this->inferShape($arg->value, $context));
            }

            return $shape;
        }

        // parent::toArray($request)
        if ($expr instanceof Expr\StaticCall
            && $expr->class instanceof Node\Name
            && $expr->class->toLowerString() === 'parent'
            && $expr->name instanceof Node\Identifier
            && $expr->name->toLowerString() === 'toarray'
        ) {
            $parent = get_parent_class($context->declaringClass);

            return $parent === false ? ArrayShape::unknown() : $this->inferToArrayShape($parent, $context);
        }

        return ArrayShape::unknown();
    }

    /**
     * Lay one shape over another, as spreading or array_merge does.
     */
    protected function overlay(ArrayShape $base, ArrayShape $top): ArrayShape
    {
        $fields = $base->fields;

        foreach ($top->fields as $name => $type) {
            // An optional field may leave the one below it in place
            $fields[$name] = $type->optional && isset($fields[$name])
                ? InferredType::union($fields[$name], $type)->withOptional($fields[$name]->optional)
                : $type;
        }

        return new ArrayShape($fields, $base->complete && $top->complete);
    }

    protected function inferArrayLiteralShape(Expr\Array_ $array, AnalysisContext $context): ArrayShape
    {
        $shape = new ArrayShape;

        /** @var array<string, InferredType> $merged */
        $merged = [];

        foreach ($array->items as $item) {
            if ($item->unpack) {
                $shape = $this->overlay($shape, $this->inferShape($item->value, $context));

                continue;
            }

            if ($item->key instanceof Scalar\String_) {
                $name = $item->key->value;
                $type = $this->inferType($item->value, $context);

                // Laravel lets an earlier merge win from a later key
                if (isset($merged[$name])) {
                    $type = $merged[$name]->optional
                        ? InferredType::union($merged[$name], $type)->withOptional($type->optional)
                        : $merged[$name];
                    unset($merged[$name]);
                }

                $shape = new ArrayShape([...$shape->fields, $name => $type], $shape->complete);

                continue;
            }

            if ($item->key === null && $this->isMergeCall($item->value)) {
                $mergeShape = $this->inferMergeShape($item->value, $context);

                // Laravel keeps the existing value when a merged key is already present
                $new = array_diff_key($mergeShape->fields, $shape->fields);
                $merged = [...$merged, ...$new];
                $shape = new ArrayShape([...$shape->fields, ...$new], $shape->complete && $mergeShape->complete);

                continue;
            }

            $shape = new ArrayShape($shape->fields, false);
        }

        return $shape;
    }

    /**
     * Check for $this->merge(...), $this->mergeWhen(...) and the like.
     *
     * @phpstan-assert-if-true Expr\MethodCall $expr
     */
    protected function isMergeCall(Expr $expr): bool
    {
        return $expr instanceof Expr\MethodCall
            && $this->isThisExpr($expr->var)
            && $expr->name instanceof Node\Identifier
            && in_array($expr->name->toString(), self::MERGE_METHODS, true)
            && ! $expr->isFirstClassCallable();
    }

    protected function inferMergeShape(Expr\MethodCall $call, AnalysisContext $context): ArrayShape
    {
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : '';

        if ($method === 'attributes') {
            return $this->inferAttributesShape($this->argument($call, 0, 'attributes'), $context);
        }

        $value = $this->argument($call, $method === 'merge' ? 0 : 1, 'value');
        $shape = $value === null ? ArrayShape::unknown() : $this->inferShape($value, $context);

        if ($method === 'merge') {
            return $shape;
        }

        $default = $this->argument($call, 2, 'default');

        return $default === null
            ? $shape->optional()
            : ArrayShape::union($shape, $this->inferShape($default, $context));
    }

    /**
     * Infer the fields of $this->attributes(['name', 'email']).
     */
    protected function inferAttributesShape(?Expr $names, AnalysisContext $context): ArrayShape
    {
        if (! $names instanceof Expr\Array_) {
            return ArrayShape::unknown();
        }

        $fields = [];
        $complete = true;

        foreach ($names->items as $item) {
            if ($item->value instanceof Scalar\String_) {
                $fields[$item->value->value] = $this->inferPropertyType($item->value->value, $context);
            } else {
                $complete = false;
            }
        }

        return new ArrayShape($fields, $complete);
    }

    /**
     * Infer a TypeScript type from an expression node.
     */
    protected function inferType(Expr $expr, AnalysisContext $context): InferredType
    {
        // $this->property
        if ($expr instanceof Expr\PropertyFetch && $this->isThisExpr($expr->var)) {
            return $expr->name instanceof Node\Identifier
                ? $this->inferPropertyType($expr->name->toString(), $context)
                : InferredType::unknown();
        }

        // $this->status->value or $this->status?->value, for a property cast to an enum
        if ($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) {
            return $this->inferEnumValueType($expr, $context);
        }

        // Explicit casts: (int), (string), (bool), (float), (double), (array)
        if ($expr instanceof Expr\Cast) {
            return new InferredType($this->inferCastType($expr));
        }

        // Scalar literals
        if ($expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_) {
            return new InferredType('number');
        }

        if ($expr instanceof Scalar\String_) {
            return new InferredType('string');
        }

        // true, false, null
        if ($expr instanceof Expr\ConstFetch) {
            return match ($expr->name->toLowerString()) {
                'true', 'false' => new InferredType('boolean'),
                'null' => new InferredType('null', nullable: true),
                default => InferredType::unknown(),
            };
        }

        // SomeResource::make($this->relation) or SomeResource::collection($this->relations)
        if ($expr instanceof Expr\StaticCall) {
            return $this->inferStaticCallType($expr, $context);
        }

        // new SomeResource($this->relation)
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return $this->inferResourceType($expr->class, $expr, $context);
        }

        // $this->when(condition, value) / $this->whenHas(...) / $this->whenNotNull(...)
        if ($expr instanceof Expr\MethodCall && $this->isThisExpr($expr->var)) {
            return $this->inferMethodCallType($expr, $context);
        }

        // Ternary: condition ? a : b, or a ?: b
        if ($expr instanceof Expr\Ternary) {
            return InferredType::union(
                $expr->if !== null
                    ? $this->inferType($expr->if, $context)
                    : $this->inferType($expr->cond, $context)->withoutNull(),
                $this->inferType($expr->else, $context),
            );
        }

        // Null coalescing: $a ?? $b
        if ($expr instanceof Expr\BinaryOp\Coalesce) {
            return InferredType::union(
                $this->inferType($expr->left, $context)->withoutNull(),
                $this->inferType($expr->right, $context),
            );
        }

        if ($expr instanceof Expr\Array_) {
            return new InferredType($this->inferArrayType($expr, $context));
        }

        return InferredType::unknown();
    }

    /**
     * Infer the type of a model attribute from its cast and column.
     */
    protected function inferPropertyType(string $property, AnalysisContext $context): InferredType
    {
        $column = $context->columns[$property] ?? InferredType::unknown();
        $type = TypeMapper::fromModelProperty($property, $context->casts) ?? $column->type;

        return new InferredType($type, nullable: $type !== 'unknown' && $column->nullable);
    }

    protected function inferEnumValueType(
        Expr\PropertyFetch|Expr\NullsafePropertyFetch $expr,
        AnalysisContext $context,
    ): InferredType {
        $isEnumValue = $expr->name instanceof Node\Identifier
            && $expr->name->toString() === 'value'
            && $expr->var instanceof Expr\PropertyFetch
            && $expr->var->name instanceof Node\Identifier
            && $this->isThisExpr($expr->var->var)
            && enum_exists($context->casts[$expr->var->name->toString()] ?? '');

        if (! $isEnumValue) {
            return InferredType::unknown();
        }

        $type = $this->inferType($expr->var, $context);

        return $expr instanceof Expr\NullsafePropertyFetch && $type->type !== 'unknown'
            ? new InferredType($type->type, nullable: true)
            : $type;
    }

    /**
     * Infer the type of a nested array literal.
     */
    protected function inferArrayType(Expr\Array_ $array, AnalysisContext $context): string
    {
        if ($array->items === []) {
            return 'unknown[]';
        }

        $isList = array_reduce(
            $array->items,
            fn (bool $carry, Node\ArrayItem $item) => $carry
                && $item->key === null && ! $item->unpack && ! $this->isMergeCall($item->value),
            true,
        );

        if ($isList) {
            return InferredType::union(...array_map(
                fn (Node\ArrayItem $item) => $this->inferType($item->value, $context),
                $array->items,
            ))->toListType();
        }

        $shape = $this->inferArrayLiteralShape($array, $context);

        if ($shape->complete && $shape->fields !== []) {
            return $shape->toInlineType();
        }

        return $shape->fields !== [] ? 'Record<string, unknown>' : TypeMapper::JSON_ARRAY;
    }

    /**
     * Infer the type from a PHP cast expression.
     */
    protected function inferCastType(Expr\Cast $cast): string
    {
        return match (true) {
            $cast instanceof Expr\Cast\Int_ => 'number',
            $cast instanceof Expr\Cast\Double => 'number',
            $cast instanceof Expr\Cast\String_ => 'string',
            $cast instanceof Expr\Cast\Bool_ => 'boolean',
            $cast instanceof Expr\Cast\Array_ => TypeMapper::JSON_ARRAY,
            $cast instanceof Expr\Cast\Object_ => 'Record<string, unknown>',
            default => 'unknown',
        };
    }

    /**
     * Infer type from static method calls like SomeResource::make() or ::collection().
     */
    protected function inferStaticCallType(Expr\StaticCall $call, AnalysisContext $context): InferredType
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            return InferredType::unknown();
        }

        return match ($call->name->toString()) {
            'make' => $this->inferResourceType($call->class, $call, $context),
            'collection' => $this->inferResourceType($call->class, $call, $context, isList: true),
            default => InferredType::unknown(),
        };
    }

    /**
     * Infer the type of a nested resource.
     *
     * Laravel omits a nested resource when the value it wraps is missing.
     */
    protected function inferResourceType(
        Node\Name $name,
        Expr\StaticCall|Expr\New_ $call,
        AnalysisContext $context,
        bool $isList = false,
    ): InferredType {
        $class = match ($name->toLowerString()) {
            'self' => $context->declaringClass,
            'static' => $context->resourceClass,
            'parent' => (string) get_parent_class($context->declaringClass),
            default => $name->toString(),
        };

        if (! is_subclass_of($class, JsonResource::class)) {
            return InferredType::unknown();
        }

        $argument = $this->argument($call, 0, 'resource');
        $wrapped = $argument === null ? InferredType::unknown() : $this->inferType($argument, $context);

        // Laravel serializes a resource that wraps null as null, but a relation to many is never null
        $nullable = $wrapped->nullable
            || (! $isList && ! is_subclass_of($class, ResourceCollection::class) && $this->mayBeEmptyRelation($argument));

        $type = new InferredType(TypeName::for($class), $wrapped->optional, $nullable);

        return $isList ? new InferredType($type->withoutNull()->toListType(), $type->optional, $type->nullable) : $type;
    }

    /**
     * Check for $this->relation or $this->whenLoaded('relation'), which are null when nothing is related.
     */
    protected function mayBeEmptyRelation(?Expr $expr): bool
    {
        if ($expr instanceof Expr\PropertyFetch && $this->isThisExpr($expr->var)) {
            // $this->resource is the wrapped model itself
            return ! $expr->name instanceof Node\Identifier || $expr->name->toString() !== 'resource';
        }

        return $expr instanceof Expr\MethodCall
            && $this->isThisExpr($expr->var)
            && $expr->name instanceof Node\Identifier
            && $expr->name->toString() === 'whenLoaded';
    }

    /**
     * Infer type from $this->when(), $this->whenLoaded(), etc.
     */
    protected function inferMethodCallType(Expr\MethodCall $call, AnalysisContext $context): InferredType
    {
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : null;

        if ($call->isFirstClassCallable()) {
            return InferredType::unknown();
        }

        // Each entry holds the position of the value, and the type used when no value is given
        [$position, $name, $fallback] = match ($method) {
            'when', 'unless', 'whenPivotLoaded' => [1, 'value', null],
            'whenPivotLoadedAs' => [2, 'value', null],
            'whenNull', 'whenNotNull' => [0, 'value', null],
            'whenHas', 'whenAppended' => [1, 'value', $this->inferNamedAttributeType($call, $context)],
            'whenLoaded' => [1, 'value', null],
            'whenCounted' => [1, 'value', new InferredType('number')],
            'whenExistsLoaded' => [1, 'value', new InferredType('boolean')],
            'whenAggregated' => [3, 'value', null],
            'transform' => [1, 'callback', null],
            default => [null, '', null],
        };

        if ($position === null) {
            return InferredType::unknown();
        }

        $value = $this->argument($call, $position, $name);
        $type = $value === null
            ? ($fallback ?? InferredType::unknown())
            : $this->inferValueType($value, $context);

        // These treat an explicit null as "no value" and pass the loaded value through
        if (in_array($method, ['whenLoaded', 'whenCounted', 'whenAggregated'], true) && $type->type === 'null') {
            $type = $fallback ?? InferredType::unknown();
        }

        if ($method === 'whenNotNull') {
            $type = $type->withoutNull();
        } elseif ($method === 'whenNull') {
            $type = new InferredType('null', nullable: true);
        }

        // Laravel returns null for a loaded relation that is empty, without calling the callback
        if ($method === 'whenLoaded' && $type->type !== 'unknown' && ! str_ends_with($type->type, '[]')) {
            $type = new InferredType($type->type, $type->optional, nullable: true);
        }

        $default = $this->argument($call, $position + 1, 'default');

        return $default === null
            ? $type->withOptional()
            : InferredType::union($type, $this->inferValueType($default, $context));
    }

    /**
     * Infer the type of the attribute named in $this->whenHas('name').
     */
    protected function inferNamedAttributeType(Expr\MethodCall $call, AnalysisContext $context): InferredType
    {
        $name = $this->argument($call, 0, 'attribute');

        return $name instanceof Scalar\String_
            ? $this->inferPropertyType($name->value, $context)
            : InferredType::unknown();
    }

    /**
     * Infer the type of a value that Laravel calls first when it is a closure.
     */
    protected function inferValueType(Expr $expr, AnalysisContext $context): InferredType
    {
        if ($expr instanceof Expr\ArrowFunction) {
            return $this->inferType($expr->expr, $context);
        }

        if (! $expr instanceof Expr\Closure) {
            return $this->inferType($expr, $context);
        }

        $types = array_map(
            fn (Node\Stmt\Return_ $return) => $return->expr === null
                ? new InferredType('null', nullable: true)
                : $this->inferType($return->expr, $context),
            $this->findReturns($expr->stmts),
        );

        return $types === [] ? InferredType::unknown() : InferredType::union(...$types);
    }

    /**
     * Get a call argument by position or name.
     */
    protected function argument(Expr\CallLike $call, int $position, string $name): ?Expr
    {
        if ($call->isFirstClassCallable()) {
            return null;
        }

        foreach ($call->getArgs() as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name === null ? $index === $position : $arg->name->toString() === $name) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * Check if an expression is $this.
     */
    protected function isThisExpr(Expr $expr): bool
    {
        return $expr instanceof Expr\Variable && $expr->name === 'this';
    }
}
