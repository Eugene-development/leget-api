<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Exceptions\GraphQLException;
use App\Models\CatalogBrand;
use App\Models\Category;
use App\Models\License;
use App\Services\ApplianceBrands;
use App\Support\BrandLogo;
use App\Support\RussianSlug;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class CreateCountertopBrand
{
    /** A brand in two materials has two independent URLs and linked tags. */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): array
    {
        $directory = app(ApplianceBrands::class);
        $license = $directory->authorize($args['licenseId'], $context->user());
        $args['value'] = Str::squish($args['value']);
        Validator::make($args, [
            'materialIds' => ['required', 'array', 'min:1', 'max:50'],
            'materialIds.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'value' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'string', 'max:255'],
        ])->validate();

        if (isset($args['logo'])) {
            app(BrandLogo::class)->validate($args['logo'], $license->id);
        }

        return DB::transaction(function () use ($license, $directory, $context, $args) {
            $locked = License::whereKey($license->id)->lockForUpdate()->firstOrFail();
            $directory->authorize($locked->id, $context->user());
            if ((int) $locked->template_id !== 1 || ! $locked->is_active || $locked->status === 'suspended') {
                throw new GraphQLException('Недоступная рубрика сайта.', 'FORBIDDEN');
            }

            $materials = Category::whereKey($args['materialIds'])->where('is_active', true)
                ->whereHas('rubric', fn ($query) => $query->where('slug', 'stoleshnica')->where('is_active', true))
                ->orderBy('id')->lockForUpdate()->get();
            if ($materials->count() !== count($args['materialIds'])) {
                throw ValidationException::withMessages(['materialIds' => 'Проверьте выбранные материалы.']);
            }

            $ids = [];
            foreach ($materials as $material) {
                $brands = $material->brands()->visibleOnSite($locked)->get();
                if ($brands->contains(fn ($brand) => Str::lower(Str::squish($brand->value)) === Str::lower($args['value']))) {
                    throw ValidationException::withMessages(['value' => "В разделе «{$material->value}» такой бренд уже есть."]);
                }

                $brand = new CatalogBrand();
                $brand->license_id = $locked->id;
                $brand->value = $args['value'];
                $brand->logo = $args['logo'] ?? null;
                $brand->description = trim($args['description'] ?? '') ?: null;
                $base = Str::limit(RussianSlug::make($brand->value) ?: 'brand', 220, '');
                $brand->slug = $base.'-'.Str::lower(Str::random(10));
                $brand->sort_order = (int) $brands->max('sort_order') + 1;
                $material->brands()->save($brand);
                $ids[] = $brand->id;
            }
            $directory->changed($locked);

            return $ids;
        });
    }
}
