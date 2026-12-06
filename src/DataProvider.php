<?php

declare(strict_types=1);

namespace Foxbyte\InertiaDataProviders;

use Closure;
use Foxbyte\InertiaDataProviders\AttributeNameFormatters\AttributeNameFormatter;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\AlwaysProp;
use Inertia\DeferProp;
use Inertia\LazyProp;
use Inertia\MergeProp;
use Inertia\OnceProp;
use Inertia\OptionalProp;
use Inertia\PropertyContext;
use Inertia\ProvidesInertiaProperty;
use Inertia\ScrollProp;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\VarDumper\VarDumper;

abstract class DataProvider implements Arrayable, Jsonable
{
    protected array|Arrayable $staticData = [];

    protected array $excludedMethods = ['__construct', 'toArray', 'toNestedArray', 'toJson', 'dd', 'dump',];

    protected array $nativeReturnTypes = [
        AlwaysProp::class,
        Closure::class,
        DeferProp::class,
        LazyProp::class,
        MergeProp::class,
        OnceProp::class,
        OptionalProp::class,
        ScrollProp::class,
    ];

    public static function collection(DataProvider|array ...$dataProviders): DataProviderCollection
    {
        return new DataProviderCollection(...$dataProviders);
    }

    public function toArray(): array
    {
        $staticData = $this->staticData instanceof Arrayable ? $this->staticData->toArray() : $this->staticData;
        $reflectionClass = new ReflectionClass($this);

        $convertedProperties = collect($reflectionClass->getProperties(ReflectionProperty::IS_PUBLIC))
            ->filter(fn (ReflectionProperty $property) => ! $property->isStatic())
            ->mapWithKeys(fn (ReflectionProperty $property) => [$property->getName() => $property->getValue($this)])
            ->map(fn ($value) => $value instanceof Arrayable ? $value->toArray() : $value);

        $convertedMethods = collect($reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC))
            ->filter(fn (ReflectionMethod $method) => ! $method->isStatic() && ! in_array($method->name, $this->excludedMethods))
            ->mapWithKeys(function (ReflectionMethod $method) {
                $returnType = $method->getReturnType();

                if ($returnType instanceof ReflectionNamedType && in_array($returnType->getName(), $this->nativeReturnTypes)) {
                    return [$method->name => $method->invoke($this)];
                }

                return [$method->name => fn () => app()->call([$this, $method->name])];
            });

        return collect()
            ->merge($staticData)
            ->merge($convertedProperties)
            ->merge($convertedMethods)
            ->mapWithKeys(fn ($value, $key) => [$this->attributeNameFormatter()($key) => $value])
            ->toArray();
    }

    /**
     * Resolves every prop, including the deferred and optional props Inertia leaves out of a first page load.
     */
    public function toNestedArray(): array
    {
        return $this->resolveNested($this->toArray(), request());
    }

    protected function resolveNested(array $props, Request $request, ?string $parentKey = null): array
    {
        foreach ($props as $key => $value) {
            $path = $parentKey === null ? (string) $key : "{$parentKey}.{$key}";

            if ($value instanceof ScrollProp) {
                $value->configureMergeIntent($request);
            }

            if (! is_string($value) && is_callable($value)) {
                $value = App::call($value);
            }

            if ($value instanceof ProvidesInertiaProperty) {
                $value = $value->toInertiaProperty(new PropertyContext($path, $props, $request));
            }

            if ($value instanceof Arrayable) {
                $value = $value->toArray();
            }

            if ($value instanceof PromiseInterface) {
                $value = $value->wait();
            }

            if ($value instanceof Responsable) {
                $response = $value->toResponse($request);

                if (method_exists($response, 'getData')) {
                    $value = $response->getData(true);
                }
            }

            $props[$key] = is_array($value) ? $this->resolveNested($value, $request, $path) : $value;
        }

        return $props;
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->toNestedArray(), $options);
    }

    public function dump(): static
    {
        VarDumper::dump($this->toNestedArray());

        return $this;
    }

    #[\JetBrains\PhpStorm\NoReturn]
    public function dd()
    {
        $this->dump();
        exit(1);
    }

    protected function attributeNameFormatter(): AttributeNameFormatter
    {
        return app()->make(config('inertia-dataproviders.attribute_name_formatter'));
    }
}
