<?php

namespace Tests\Unit\GraphQL\Queries;

use App\Exceptions\GraphQLException;
use App\Enums\Role;
use App\GraphQL\Mutations\CreateTag;
use App\GraphQL\Mutations\DeleteApplianceBrand;
use App\GraphQL\Mutations\DeleteTag;
use App\GraphQL\Mutations\MovePageComponent;
use App\GraphQL\Mutations\SetSharedProjectVisibility;
use App\GraphQL\Mutations\ToggleCategory;
use App\GraphQL\Mutations\UpdateTag;
use App\GraphQL\Mutations\UpsertApplianceBrand;
use App\GraphQL\Mutations\UpsertPageComponent;
use App\GraphQL\Queries\HiddenSharedProjects;
use App\GraphQL\Queries\RenderPage;
use App\GraphQL\Queries\SearchSite;
use App\Models\ApplianceBrand;
use App\Models\CatalogBrand;
use App\Models\Category;
use App\Models\Component;
use App\Models\ComponentVariant;
use App\Models\License;
use App\Models\MebelProject;
use App\Models\Page;
use App\Models\PageComponent;
use App\Models\Rubric;
use App\Models\Tag;
use App\Models\TagGroup;
use App\Models\TemplatePage;
use App\Models\User;
use App\Services\ApplianceBrands;
use App\Services\BrandTags;
use App\Services\CatalogVisibility;
use App\Services\PublicSitePages;
use App\Services\SiteSearch;
use App\Services\TemplateService;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Tests\TestCase;

class RenderPageTest extends TestCase
{
    use RefreshDatabase;

    private RenderPage $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = app(RenderPage::class);

        Schema::create('template_pages', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->unsignedInteger('template_id');
            $table->string('slug');
            $table->integer('page_number');
            $table->string('name')->nullable();
            $table->timestamps();
            $table->unique(['template_id', 'slug']);
            $table->unique(['template_id', 'page_number']);
        });

        Schema::create('components', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->unsignedInteger('template_id');
            $table->char('page_id', 26);
            $table->string('type');
            $table->integer('component_number');
            $table->string('name')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['template_id', 'page_id', 'type']);
            $table->unique(['template_id', 'page_id', 'component_number']);
        });

        Schema::create('component_variants', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('component_id', 26);
            $table->integer('version');
            $table->string('name')->nullable();
            $table->string('article')->unique();
            $table->string('status', 16)->default('draft');
            $table->timestamps();
            $table->unique(['component_id', 'version']);
        });

        // Create licenses table (migrations live in leget-db, not leget-api)
        if (! Schema::hasTable('licenses')) {
            Schema::create('licenses', function (Blueprint $table) {
            $table->softDeletes();
                $table->string('id', 26)->primary();
                $table->foreignId('user_id')->constrained()->onDelete('cascade');
                $table->string('domain')->unique();
                $table->string('name')->nullable();
                $table->text('meta_description')->nullable();
                $table->json('catalog_settings')->nullable();
                $table->unsignedInteger('template_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('status')->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pages')) {
            Schema::create('pages', function (Blueprint $table) {
                $table->id();
                $table->string('license_id', 26);
                $table->string('slug');
                $table->string('seo_title')->nullable();
                $table->text('seo_description')->nullable();
                $table->text('seo_keywords')->nullable();
                $table->timestamps();

                $table->foreign('license_id')
                    ->references('id')
                    ->on('licenses')
                    ->onDelete('cascade');

                $table->unique(['license_id', 'slug']);
            });
        }

        (require base_path('../leget-db/database/migrations/2026_10_03_100002_page_drafts_and_revisions.php'))->up();

        if (! Schema::hasTable('rubrics')) {
            Schema::create('rubrics', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->ulid('key')->unique();
                $table->boolean('is_active')->default(true);
                $table->string('value');
                $table->string('slug')->unique();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('categories')) {
            Schema::create('categories', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->ulid('key')->unique();
                $table->ulid('rubric_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_enabled')->default(true);
                $table->string('value');
                $table->string('slug')->unique();
                $table->text('description')->nullable();
                $table->text('full_description')->nullable();
                $table->string('logo')->nullable();
                $table->string('seo_title')->nullable();
                $table->text('seo_description')->nullable();
                $table->string('seo_keywords')->nullable();
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        Schema::create('catalog_brands', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('category_id')->constrained('categories');
            $table->string('slug');
            $table->string('value');
            $table->text('description')->nullable();
            $table->text('full_description')->nullable();
            $table->string('logo')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['category_id', 'slug']);
        });

        (require base_path('../leget-db/database/migrations/2026_12_12_000001_add_license_to_catalog_brands.php'))->up();
        if (! Schema::hasTable('mebel_projects')) {
            Schema::create('mebel_projects', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->ulid('key')->nullable();
                $table->ulid('category_id');
                $table->ulid('license_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('value')->nullable();
                $table->string('slug')->nullable();
                $table->text('short_description')->nullable();
                $table->date('completed_at')->nullable();
                $table->string('object_address')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        (require base_path('../leget-db/database/migrations/2026_09_14_120000_create_project_tags_tables.php'))->up();
        (require base_path('../leget-db/database/migrations/2026_09_17_180000_create_appliance_brands_table.php'))->up();
        (require base_path('../leget-db/database/migrations/2026_09_17_190000_add_rubric_to_site_brands.php'))->up();
        (require base_path('../leget-db/database/migrations/2026_09_18_120000_add_tag_destinations.php'))->up();

        // Лента `/projects` подгружает кадры работ — без таблицы eager load падает.
        if (! Schema::hasTable('images')) {
            Schema::create('images', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->ulid('key')->nullable();
                $table->string('path')->nullable();
                $table->string('hash')->nullable();
                $table->string('filename')->nullable();
                $table->string('original_name')->nullable();
                $table->string('mime_type')->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->ulid('parentable_id')->nullable();
                $table->string('parentable_type')->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    /**
     * Ключ кэша ответа RenderPage.
     *
     * Версия берётся из самого резолвера, а не пишется литералом: literal `v3`
     * стоял здесь в шести местах и сломал тесты в тот же час, когда контракт
     * ответа изменился и версию подняли. Тест обязан следовать за константой,
     * а не дублировать её.
     */
    private function renderCacheKey(string $licenseId, string $slug): string
    {
        $version = (new \ReflectionClass(RenderPage::class))->getConstant('CACHE_VERSION');

        return "render:{$version}:{$licenseId}:{$slug}".app(CatalogVisibility::class)->cacheSuffix(License::findOrFail($licenseId));
    }

    private function createContext(array $headers = [], ?User $user = null): GraphQLContext
    {
        $request = Request::create('/graphql', 'POST');

        foreach ($headers as $key => $value) {
            $request->headers->set($key, $value);
        }

        $context = $this->createMock(GraphQLContext::class);
        $context->method('request')->willReturn($request);
        if ($user !== null) {
            $context->method('user')->willReturn($user);
        }

        return $context;
    }

    private function createResolveInfo(): ResolveInfo
    {
        return $this->createMock(ResolveInfo::class);
    }

    public function test_promo2_kitchens_use_live_catalog_and_never_saved_component_items(): void
    {
        $this->assertPromo2GalleryUsesCatalog('KitchensGallery', '/kitchens', 'kuhni');
    }

    public function test_promo2_wardrobes_use_live_catalog_and_never_saved_component_items(): void
    {
        $this->assertPromo2GalleryUsesCatalog('WardrobesGallery', '/wardrobes', 'shkafy');
    }

    private function assertPromo2GalleryUsesCatalog(string $componentType, string $slug, string $categorySlug): void
    {
        Schema::table('mebel_projects', fn (Blueprint $table) => $table->integer('sort_order')->default(0));
        $license = $this->createLicense(['template_id' => 2]);
        $category = $this->createMebelCategory(['slug' => $categorySlug]);
        $page = Page::create(['license_id' => $license->id, 'slug' => $slug]);
        PageComponent::create(['license_id' => $license->id, 'page_id' => $page->id, 'type' => $componentType,
            'data' => ['heading' => 'Наши кухни', 'items' => [['title' => 'Устаревший массив']]]]);
        $own = $this->createProject($category, ['license_id' => $license->id, 'value' => 'Кухня из БД', 'slug' => 'own']);
        $own->images()->create(['key' => (string) Str::ulid(), 'path' => 'https://example.com/own.webp', 'sort_order' => 1]);
        $this->createProject($category, ['license_id' => null, 'value' => 'Общая кухня', 'slug' => 'shared']);
        $context = $this->createContext(['X-Forwarded-Host' => $license->domain]);
        $render = fn () => collect(($this->resolver)(null, ['slug' => $slug], $context, $this->createResolveInfo())['page']['componentsData'])->firstWhere('type', $componentType)['data'];
        $data = $render();
        $this->assertSame('Наши кухни', $data['heading']);
        $this->assertCount(1, $data['items']);
        $this->assertSame($own->id, $data['items'][0]['id']);
        $this->assertSame('Кухня из БД', $data['items'][0]['title']);
        $own->update(['is_active' => false]);
        Cache::flush();
        $this->assertSame([], $render()['items']);
        $context = $this->createMock(GraphQLContext::class);
        $context->method('user')->willReturn($license->user);
        $saved = app(UpsertPageComponent::class)(null, ['page_id' => $page->id, 'license_id' => $license->id,
            'type' => $componentType, 'data' => ['heading' => 'Новый заголовок', 'items' => $data['items']]], $context, $this->createResolveInfo());
        $this->assertSame(['heading' => 'Новый заголовок'], $saved->data);
    }

    public function test_promo2_equipment_renders_defaults_and_saves_nested_content_per_site(): void
    {
        $license = $this->createLicense(['template_id' => 2, 'domain' => 'equipment.example.com']);
        $other = $this->createLicense(['template_id' => 2, 'domain' => 'equipment-other.example.com']);
        $read = fn (License $site) => ($this->resolver)(null, ['slug' => '/equipment'],
            $this->createContext(['X-Forwarded-Host' => $site->domain]), $this->createResolveInfo());
        $initial = $read($license);
        $types = array_column($initial['page']['componentsData'], 'type');
        $this->assertSame(['EquipmentHero', 'EquipmentAppliances', 'EquipmentWorktops',
            'EquipmentPlumbing', 'EquipmentLighting', 'EquipmentStorage', 'EquipmentCTA'], $types);
        $this->assertSame(0, PageComponent::where('license_id', $license->id)->count());
        $context = $this->createMock(GraphQLContext::class);
        $context->method('user')->willReturn($license->user);
        $defaults = config('templates')[2]['pages']['/equipment'][2]['defaults'];
        $defaults['items'][1]['title'] = 'Акрил по нашему проекту';
        $defaults['items'][0]['description'] = '';
        app(UpsertPageComponent::class)(null, ['page_id' => 'slug:/equipment',
            'license_id' => $license->id, 'type' => 'EquipmentWorktops', 'data' => $defaults],
            $context, $this->createResolveInfo());
        $blocks = collect($read($license)['page']['componentsData'])->keyBy('type');
        $this->assertSame($defaults['items'], $blocks['EquipmentWorktops']['data']['items']);
        $otherBlocks = collect($read($other)['page']['componentsData'])->keyBy('type');
        $this->assertSame('Акрил', $otherBlocks['EquipmentWorktops']['data']['items'][1]['title']);
        $this->assertSame(1, PageComponent::where('license_id', $license->id)->count());
    }

    private function createLicense(array $attributes = []): License
    {
        $user = User::create([
            'name' => 'Test User',
            'email' => 'test-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]);

        return License::create(array_merge([
            'user_id' => $user->id,
            'domain' => 'example.com',
            'name' => 'Test Site',
            'meta_description' => 'A test site',
            'is_active' => true,
            'status' => 'active',
        ], $attributes));
    }

    public function test_promo_strip_receives_both_action_groups_and_respects_disabled_extra_block(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $page = Page::create(['license_id' => $license->id, 'slug' => '/actions']);

        $primary = PageComponent::create([
            'page_id' => $page->id,
            'license_id' => $license->id,
            'type' => 'ActionsCards',
            'data' => ['cards' => [['id' => 'gift', 'title' => 'Техника в подарок', 'badge' => 'Подарок']]],
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $extra = PageComponent::create([
            'page_id' => $page->id,
            'license_id' => $license->id,
            'type' => 'ActionsCardsExtra',
            'data' => ['cards' => [['id' => 'repeat', 'title' => 'Особое предложение', 'badge' => 'Для постоянных клиентов']]],
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $readCards = fn () => (new \ReflectionMethod(RenderPage::class, 'getActionCards'))
            ->invoke($this->resolver, $license);

        $this->assertSame('Техника в подарок', $readCards()['primary'][0]['title']);
        $this->assertSame('Особое предложение', $readCards()['extra'][0]['title']);

        $extra->update(['is_active' => false]);
        $this->assertSame([], $readCards()['extra']);
        $this->assertCount(1, $readCards()['primary']);
    }

    public function test_company_actions_round_trip_without_changing_novostroy_cards(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $context = $this->createMock(GraphQLContext::class);
        $context->method('user')->willReturn($license->user);
        $save = fn (string $type, array $data) => app(UpsertPageComponent::class)(null, [
            'page_id' => 'slug:/actions', 'license_id' => $license->id, 'type' => $type, 'data' => $data,
        ], $context, $this->createResolveInfo());
        $primary = ['cards' => [['id' => 'own', 'title' => 'Новострой', 'icon' => 'M6 18 18 6']]];
        $save('ActionsCards', $primary);
        $companies = ['companies' => [
            ['id' => 'one', 'name' => 'Компания 1', 'cards' => [['id' => 'offer', 'title' => 'Акция 1', 'icon' => 'M12 3 4 6v6']]],
            ['id' => 'two', 'name' => 'Компания 2', 'cards' => [['id' => 'offer', 'title' => 'Акция 2', 'icon' => 'M4 4h16v16H4Z']]],
        ]];
        $row = $save('ActionsCardsExtra', $companies);
        $this->assertSame($companies, $row->fresh()->data);
        $companies['companies'][1]['cards'][0]['title'] = 'Изменённая акция';
        $companies['companies'][1]['cards'][0]['icon'] = 'M3 3h7l11 11-7 7L3 10V3Z';
        $companies['companies'][0]['enabled'] = false;
        $companies['companies'] = array_reverse($companies['companies']);
        $this->assertSame($companies, $save('ActionsCardsExtra', $companies)->fresh()->data);
        $rendered = app(TemplateService::class)->getMergedPageComponents($license->id, (string) $row->page_id);
        $this->assertSame($companies, $rendered->firstWhere('type', 'ActionsCardsExtra')->data);
        $this->assertSame($primary, $rendered->firstWhere('type', 'ActionsCards')->data);
        $save('ActionsCardsExtra', ['companies' => []]);
        $this->assertSame(['companies' => []], $row->fresh()->data);
        $this->assertSame(2, PageComponent::count());
    }

    public function test_company_actions_preserve_groups_in_strip_and_draft_without_large_card_fields(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $page = Page::create(['license_id' => $license->id, 'slug' => '/actions']);
        $companies = [
            ['id' => 'one', 'name' => 'Компания 1', 'cards' => [
                ['id' => 'gift', 'title' => 'Подарок', 'badge' => 'Бесплатно', 'icon' => 'svg-path', 'description' => 'Long text'],
                ['id' => 'hidden', 'title' => 'Выключена', 'enabled' => false],
            ]],
            ['id' => 'two', 'name' => 'Компания 2', 'enabled' => false, 'cards' => [['id' => 'gift', 'title' => 'Другая акция']]],
            ['id' => 'empty', 'name' => 'Без акций', 'cards' => []],
        ];
        $component = PageComponent::create([
            'page_id' => $page->id, 'license_id' => $license->id, 'type' => 'ActionsCardsExtra',
            'data' => ['companies' => $companies, 'cards' => [['title' => 'Legacy']]],
            'is_active' => true, 'sort_order' => 2,
        ]);
        $reader = new \ReflectionMethod(RenderPage::class, 'getActionCards');
        $result = $reader->invoke($this->resolver, $license);
        $this->assertNull($result['primary']);
        $groups = $result['extra']['companies'];
        $this->assertCount(3, $groups);
        $this->assertSame(['one', 'two', 'empty'], array_column($groups, 'id'));
        $this->assertFalse($groups[0]['cards'][1]['enabled']);
        $this->assertFalse($groups[1]['enabled']);
        $this->assertSame([], $groups[2]['cards']);
        $this->assertArrayNotHasKey('icon', $groups[0]['cards'][0]);
        $this->assertArrayNotHasKey('description', $groups[0]['cards'][0]);

        $snapshot = ['page' => ['slug' => '/actions'], 'components' => [$component->toArray()]];
        $this->assertSame($result, $reader->invoke($this->resolver, $license, $snapshot));
        $snapshot['components'][0]['data'] = ['companies' => []];
        $this->assertSame(['companies' => []], $reader->invoke($this->resolver, $license, $snapshot)['extra']);
        $component->update(['data' => ['companies' => []]]);
        $this->assertSame(['companies' => []], $reader->invoke($this->resolver, $license)['extra']);
        $component->update(['is_active' => false]);
        $this->assertSame([], $reader->invoke($this->resolver, $license)['extra']);
    }

    public function test_brand_tags_are_links_scoped_to_site_and_preserved_after_delete(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other.example.com', 'template_id' => 1]);
        foreach (['santehnika', 'bytovaya-tehnika', 'stoleshnica', 'mebel'] as $slug) {
            $rubrics[$slug] = Rubric::create(['key' => (string) Str::ulid(), 'slug' => $slug, 'value' => $slug]);
        }
        $shared = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubrics['bytovaya-tehnika']->id, 'slug' => 'bosch', 'value' => 'Bosch']);
        $material = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubrics['stoleshnica']->id, 'slug' => 'quartz', 'value' => 'Кварц']);
        $stone = CatalogBrand::create(['category_id' => $material->id, 'slug' => 'stone', 'value' => 'Stone']);
        $site = ApplianceBrand::create(['license_id' => $license->id, 'rubric_slug' => 'santehnika', 'slug' => 'bosch', 'value' => 'Bosch']);
        $this->assertDatabaseCount('tags', 3);
        $siteTag = Tag::where('target_type', 'site_brand')->sole();
        $present = app(BrandTags::class)->present(Tag::all(), $license)->keyBy('id');
        $this->assertSame('/santehnika/bosch', $present[$siteTag->id]['href']);
        $this->assertContains('/bytovaya-tehnika/bosch', $present->pluck('href')->all());
        $this->assertContains('/stoleshnica/quartz/stone', $present->pluck('href')->all());
        $this->assertCount(2, app(BrandTags::class)->present(Tag::all(), $other));
        $query = '{ tagGroups(rubric: "mebel") { slug tags { id name href managed } } siteMap }';
        $response = $this->withHeader('X-Forwarded-Host', $license->domain)->postJson('/graphql', ['query' => $query])->assertJsonMissingPath('errors');
        $this->assertCount(6, $response->json('data.tagGroups'));
        $this->assertContains('/santehnika/bosch', $response->json('data.siteMap'));
        foreach ($response->json('data.tagGroups') as $group) {
            foreach ($group['tags'] as $tag) {
                $this->assertTrue($tag['managed']);
                $this->assertContains($tag['href'], $response->json('data.siteMap'));
            }
        }
        $furniture = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubrics['mebel']->id, 'slug' => 'kitchens', 'value' => 'Кухни']);
        $project = MebelProject::create(['category_id' => $furniture->id, 'license_id' => $license->id, 'slug' => 'project', 'value' => 'Проект']);
        $project->tags()->attach($siteTag);
        $render = ($this->resolver)(null, ['slug' => '/mebel/kitchens/project'], $this->brandContext($license), $this->createResolveInfo());
        $hero = collect($render['page']['componentsData'])->firstWhere('type', 'MebelProjectHero');
        $this->assertSame('/santehnika/bosch', $hero['data']['project']['tags'][0]['href']);
        $site->update(['value' => 'Новое название']);
        $this->assertSame($siteTag->id, Tag::where('target_type', 'site_brand')->sole()->id);
        $this->assertSame('Новое название', $siteTag->fresh()->name);
        $site->delete();
        $this->assertNull(app(BrandTags::class)->present($project->fresh()->tags, $license)->first()['href']);
        $this->assertCount(1, $project->fresh()->tags);
        $this->assertNotContains('/santehnika/bosch', app(PublicSitePages::class)->paths($license));
        $site->restore();
        $this->assertSame('/santehnika/bosch', app(BrandTags::class)->present($project->fresh()->tags, $license)->first()['href']);
        $license->catalog_settings = ['categories' => [$site->id => false, $material->id => false]];
        $license->save();
        $paths = app(PublicSitePages::class)->paths($license);
        $this->assertNotContains('/santehnika/bosch', $paths);
        $this->assertNotContains('/stoleshnica/quartz/stone', $paths);
        $this->assertNotContains('/favorites', $paths);
        $this->assertNotContains('/mebel/{category}', $paths);
    }

    public function test_shared_brand_override_keeps_tag_identity_and_managed_tags_cannot_be_edited(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'bytovaya-tehnika', 'value' => 'Техника']);
        $shared = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'slug' => 'bosch', 'value' => 'Bosch']);
        $tag = Tag::where('target_type', 'category')->sole();
        $override = ApplianceBrand::create(['license_id' => $license->id, 'source_category_id' => $shared->id, 'rubric_slug' => 'bytovaya-tehnika', 'slug' => 'bosch', 'value' => 'Bosch local']);
        $this->assertDatabaseCount('tags', 1);
        $this->assertSame('Bosch local', app(BrandTags::class)->present(collect([$tag]), $license)->first()['name']);
        foreach ([UpdateTag::class, DeleteTag::class] as $mutation) {
            try {
                app($mutation)(null, $mutation === UpdateTag::class ? ['input' => ['id' => $tag->id, 'name' => 'Broken']] : ['id' => $tag->id], $this->brandContext($license));
                $this->fail('Managed tag mutation must be rejected');
            } catch (GraphQLException) {
                $this->assertSame('Bosch', $tag->fresh()->name);
            }
        }
        $override->delete();
        $this->assertNull(app(BrandTags::class)->present(collect([$tag]), $license)->first()['href']);
    }

    public function test_countertop_brand_creation_is_atomic_scoped_and_refreshes_the_directory(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $site = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['template_id' => 1, 'domain' => 'other.example.com']);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'stoleshnica', 'value' => 'Столешницы']);
        $ids = [];
        foreach (['quartz', 'wood', 'ceramic'] as $slug) {
            $ids[] = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'slug' => $slug, 'value' => $slug, 'is_enabled' => true])->id;
        }
        $render = fn ($license, $path) => collect(($this->resolver)(null, ['slug' => $path], $this->brandContext($license), $this->createResolveInfo())['page']['componentsData']);
        $this->assertEmpty($render($site, '/stoleshnica')->firstWhere('type', 'StoleshnicaBrands')['data']['brands']);
        $query = 'mutation($license: ID!, $ids: [ID!]!, $name: String!, $logo: String) { createCountertopBrand(licenseId: $license, materialIds: $ids, value: $name, logo: $logo) }';
        $send = fn ($license, $ids, $name, $logo = null) => $this->postJson('/graphql', ['query' => $query, 'variables' => compact('license', 'ids', 'name', 'logo')])->assertOk();
        $this->actingAs($site->user, 'api');
        $send($other->id, [$ids[0]], 'Brand')->assertJsonStructure(['errors']);
        $send($site->id, [$ids[0], (string) Str::ulid()], 'Brand')->assertJsonStructure(['errors']);
        $send($site->id, [$ids[0]], '   ')->assertJsonStructure(['errors']);
        $send($site->id, [$ids[0]], 'Brand', $this->brandLogo($other))->assertJsonStructure(['errors']);
        $logo = $this->brandLogo($site);
        $send($site->id, [$ids[0]], 'Brand', str_replace('.png', '.webp', $logo))->assertJsonStructure(['errors']);
        $this->assertDatabaseCount('catalog_brands', 0);
        $send($site->id, [$ids[1], $ids[2]], '  Brand  ', $logo)->assertJsonMissingPath('errors')->assertJsonCount(2, 'data.createCountertopBrand');
        $send($site->id, [$ids[0], $ids[1]], 'brand')->assertJsonStructure(['errors']);
        $this->assertDatabaseCount('catalog_brands', 2);
        $this->assertDatabaseCount('tags', 2);
        $components = $render($site, '/stoleshnica');
        $cards = $components->firstWhere('type', 'StoleshnicaBrands')['data']['brands'];
        $this->assertCount(2, $cards);
        $this->assertEqualsCanonicalizing($cards, collect($components->firstWhere('type', 'StoleshnicaSidebar')['data']['categories'])->pluck('brands')->collapse()->all());
        $this->assertEmpty($render($other, '/stoleshnica')->firstWhere('type', 'StoleshnicaBrands')['data']['brands']);
        $this->assertEmpty(app(BrandTags::class)->present(Tag::all(), $other));
        $this->assertEqualsCanonicalizing(array_column($cards, 'href'), app(BrandTags::class)->present(Tag::all(), $site)->pluck('href')->all());
        foreach ($cards as $card) {
            $this->assertDatabaseHas('tags', ['target_type' => 'catalog_brand', 'target_id' => $card['id'], 'license_id' => $site->id]);
            $this->assertSame($logo, $card['logo']);
            $hero = $render($site, $card['href'])->firstWhere('type', 'StoleshnicaBrandHero')['data'];
            $this->assertSame('Brand', $hero['title']);
            $this->assertSame($logo, $hero['logo']);
            $this->assertNotContains($card['href'], app(\App\Services\PublicSitePages::class)->paths($other));
        }
        $send($site->id, [$ids[0]], 'Без логотипа')->assertJsonMissingPath('errors');
        $this->assertDatabaseHas('catalog_brands', ['category_id' => $ids[0], 'logo' => null]);
        $this->expectException(GraphQLException::class);
        $render($other, $cards[0]['href']);
    }

    public function test_same_countertop_brand_name_can_link_to_different_materials(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'stoleshnica', 'value' => 'Столешницы']);
        foreach (['quartz', 'acrylic'] as $slug) {
            $category = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'slug' => $slug, 'value' => $slug]);
            CatalogBrand::create(['category_id' => $category->id, 'slug' => 'brand', 'value' => 'Brand']);
        }
        $this->assertDatabaseCount('tags', 2);
        $this->assertSame(['/stoleshnica/quartz/brand', '/stoleshnica/acrylic/brand'], app(BrandTags::class)->present(Tag::all(), $license)->pluck('href')->all());
    }

    public function test_plumbing_brand_graphql_crud_tags_and_public_pages(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other.example.com', 'template_id' => 1]);
        Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'santehnika', 'value' => 'Сантехника']);
        $context = $this->brandContext($license);
        $tag = Tag::create(['tag_group_id' => TagGroup::where('slug', 'plumbing-type')->value('id'), 'name' => 'Мойки', 'normalized_name' => 'мойки']);
        $input = ['value' => 'Brand', 'logo' => $this->brandLogo($license), 'description' => '<!--leget-rich-text:v1--><p><strong>Сантехника</strong></p>', 'tag_ids' => [$tag->id]];
        ($this->resolver)(null, ['slug' => '/santehnika'], $context, $this->createResolveInfo());
        $query = 'mutation($license: ID!, $rubric: BrandRubric!, $input: ApplianceBrandInput!) { upsertApplianceBrand(licenseId: $license, rubric: $rubric, input: $input) { id slug value tags { id } } }';
        $this->actingAs($license->user, 'api');
        $response = $this->postJson('/graphql', ['query' => $query, 'variables' => ['license' => $license->id, 'rubric' => 'PLUMBING', 'input' => $input]])->assertOk()->assertJsonMissingPath('errors');
        $id = $response->json('data.upsertApplianceBrand.id');
        $this->assertDatabaseHas('appliance_brands', ['id' => $id, 'rubric_slug' => 'santehnika']);
        $directory = ($this->resolver)(null, ['slug' => '/santehnika'], $context, $this->createResolveInfo());
        $this->assertCount(1, collect($directory['page']['componentsData'])->firstWhere('type', 'SantehnikaSidebar')['data']['brands']);
        $page = ($this->resolver)(null, ['slug' => '/santehnika/brand'], $context, $this->createResolveInfo());
        $components = collect($page['page']['componentsData']);
        $this->assertSame($input['logo'], $components->firstWhere('type', 'SantehnikaBrandHero')['data']['logo']);
        $this->assertSame('Мойки', $components->firstWhere('type', 'SantehnikaBrandHero')['data']['tags'][0]['name']);
        $this->assertSame($input['description'], $components->firstWhere('type', 'BrandAbout')['data']['description']);
        $this->assertContains('/santehnika/brand', app(SiteSearch::class)->paths($license));
        $this->assertNotContains('/santehnika/brand', app(SiteSearch::class)->paths($other));
        $this->postJson('/graphql', ['query' => $query, 'variables' => ['license' => $license->id, 'rubric' => 'PLUMBING', 'input' => [...$input, 'id' => $id, 'value' => 'Новое имя']]])->assertJsonMissingPath('errors')->assertJsonPath('data.upsertApplianceBrand.slug', 'brand');
        // Same name/slug in a different rubric is independent.
        $this->postJson('/graphql', ['query' => $query, 'variables' => ['license' => $license->id, 'rubric' => 'APPLIANCES', 'input' => [...$input, 'tag_ids' => []]]])->assertJsonMissingPath('errors')->assertJsonPath('data.upsertApplianceBrand.slug', 'brand');
        app(UpdateTag::class)(null, ['input' => ['id' => $tag->id, 'name' => 'Кухонные мойки']], $context);
        $page = ($this->resolver)(null, ['slug' => '/santehnika/brand'], $context, $this->createResolveInfo());
        $this->assertSame('Кухонные мойки', collect($page['page']['componentsData'])->firstWhere('type', 'SantehnikaBrandHero')['data']['tags'][0]['name']);
        app(DeleteTag::class)(null, ['id' => $tag->id], $context);
        $this->assertDatabaseMissing('taggables', ['tag_id' => $tag->id]);
        $this->postJson('/graphql', ['query' => 'mutation($license: ID!, $id: ID!) { deleteApplianceBrand(licenseId: $license, rubric: PLUMBING, id: $id) { id } }', 'variables' => ['license' => $license->id, 'id' => $id]])->assertJsonMissingPath('errors');
        $this->assertSoftDeleted('appliance_brands', ['id' => $id]);
        $this->assertContains('/bytovaya-tehnika/brand', app(SiteSearch::class)->paths($license->fresh()));
        $this->assertNotContains('/santehnika/brand', app(SiteSearch::class)->paths($license->fresh()));
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/santehnika/brand'], $context, $this->createResolveInfo());
    }

    public function test_lighting_brand_sidebar_cards_and_public_page_use_the_same_directory(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'lighting-other.example.com', 'template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'osveshchenie', 'value' => 'Освещение']);
        DB::table('tag_groups')->insertOrIgnore([
            'slug' => 'lighting-brand', 'name' => 'Бренд освещения', 'sort_order' => 9,
        ]);
        $shared = Category::create([
            'key' => (string) Str::ulid(), 'rubric_id' => $rubric->id,
            'slug' => 'maytoni', 'value' => 'Maytoni', 'description' => 'Светильники Maytoni',
        ]);
        $context = $this->brandContext($license);
        $catalog = ($this->resolver)(null, ['slug' => '/osveshchenie'], $context, $this->createResolveInfo());
        $components = collect($catalog['page']['componentsData'])->keyBy('type');
        $this->assertSame(['maytoni'], collect($components['OsveshchenieSidebar']['data']['brands'])->pluck('slug')->all());
        $this->assertSame(['maytoni'], collect($components['OsveshchenieBrands']['data']['brands'])->pluck('slug')->all());

        $brand = ($this->resolver)(null, ['slug' => '/osveshchenie/maytoni'], $context, $this->createResolveInfo());
        $hero = collect($brand['page']['componentsData'])->firstWhere('type', 'OsveshchenieBrandHero');
        $this->assertSame('Maytoni', $hero['data']['title']);
        $this->assertSame('maytoni', $hero['data']['brandSlug']);
        $this->assertContains('/osveshchenie/maytoni', app(SiteSearch::class)->paths($license));

        $query = 'mutation($license: ID!, $input: ApplianceBrandInput!) { upsertApplianceBrand(licenseId: $license, rubric: LIGHTING, input: $input) { id slug } }';
        $this->actingAs($license->user, 'api');
        $response = $this->postJson('/graphql', ['query' => $query, 'variables' => [
            'license' => $license->id,
            'input' => ['value' => 'Новый свет', 'description' => 'Описание бренда', 'logo' => $this->brandLogo($license), 'tag_ids' => []],
        ]])->assertOk()->assertJsonMissingPath('errors');
        $id = $response->json('data.upsertApplianceBrand.id');
        $slug = $response->json('data.upsertApplianceBrand.slug');
        $this->assertDatabaseHas('appliance_brands', ['id' => $id, 'rubric_slug' => 'osveshchenie']);
        $autoTag = Tag::where('target_type', 'site_brand')->where('target_id', $id)->firstOrFail();
        $this->assertSame('/osveshchenie/'.$slug, app(BrandTags::class)->present(collect([$autoTag]), $license)->first()['href']);
        $this->assertContains('/osveshchenie/'.$slug, app(SiteSearch::class)->paths($license->fresh()));
        $this->assertNotContains('/osveshchenie/'.$slug, app(SiteSearch::class)->paths($other));

        app(ToggleCategory::class)(null, ['license_id' => $license->id, 'id' => $shared->id, 'is_enabled' => false], $context, $this->createResolveInfo());
        $this->assertNotContains('/osveshchenie/maytoni', app(SiteSearch::class)->paths($license->fresh()));
        $this->assertContains('/osveshchenie/maytoni', app(SiteSearch::class)->paths($other));
    }

    public function test_doors_and_windows_share_the_brand_workflow_and_keep_sites_isolated(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other-brands.example.com', 'template_id' => 1]);
        $context = $this->brandContext($license);
        $this->actingAs($license->user, 'api');
        foreach (['dveri' => ['Dveri', 'DOORS', 'door'], 'okna' => ['Okna', 'WINDOWS', 'window']] as $rubricSlug => [$prefix, $enum, $group]) {
            Rubric::create(['key' => (string) Str::ulid(), 'slug' => $rubricSlug, 'value' => $rubricSlug]);
            DB::table('tag_groups')->insertOrIgnore([
                ['slug' => $group.'-brand', 'name' => 'Бренд', 'sort_order' => 11],
                ['slug' => $group.'-type', 'name' => 'Тип', 'sort_order' => 12],
            ]);
            try {
                app(CreateTag::class)(null, ['input' => [
                    'tag_group_id' => TagGroup::where('slug', $group.'-brand')->value('id'), 'name' => 'Ручной бренд',
                ]], $context);
                $this->fail('Brand tag created without a brand');
            } catch (GraphQLException $exception) {
                $this->assertSame('BRAND_TAG_AUTOMATIC', $exception->getErrorCode());
            }
            $empty = ($this->resolver)(null, ['slug' => '/'.$rubricSlug], $context, $this->createResolveInfo());
            $this->assertSame([], collect($empty['page']['componentsData'])->firstWhere('type', $prefix.'Brands')['data']['brands']);
            $shared = Category::create([
                'key' => (string) Str::ulid(), 'rubric_id' => Rubric::where('slug', $rubricSlug)->value('id'),
                'slug' => $rubricSlug.'-shared', 'value' => 'Общий бренд', 'description' => 'Краткое описание',
                'full_description' => 'Полное описание',
            ]);
            Cache::flush();
            $catalog = ($this->resolver)(null, ['slug' => '/'.$rubricSlug], $context, $this->createResolveInfo());
            $components = collect($catalog['page']['componentsData'])->keyBy('type');
            $this->assertSame($components[$prefix.'Sidebar']['data']['brands'], $components[$prefix.'Brands']['data']['brands']);
            $brandPage = ($this->resolver)(null, ['slug' => '/'.$rubricSlug.'/'.$shared->slug], $context, $this->createResolveInfo());
            $brandComponents = collect($brandPage['page']['componentsData'])->keyBy('type');
            $this->assertSame('Общий бренд', $brandComponents[$prefix.'BrandHero']['data']['title']);
            $this->assertSame('Краткое описание', $brandComponents[$prefix.'BrandHero']['data']['description']);
            $this->assertSame('Полное описание', $brandComponents['BrandAbout']['data']['description']);

            $query = 'mutation($license: ID!, $rubric: BrandRubric!, $input: ApplianceBrandInput!) { upsertApplianceBrand(licenseId: $license, rubric: $rubric, input: $input) { id slug } }';
            $typeTag = Tag::create(['tag_group_id' => TagGroup::where('slug', $group.'-type')->value('id'), 'name' => 'Тип изделия', 'normalized_name' => 'тип изделия']);
            $input = ['value' => 'Свой бренд '.$rubricSlug, 'description' => 'Описание собственного бренда', 'logo' => $this->brandLogo($license), 'tag_ids' => [$typeTag->id]];
            $response = $this->postJson('/graphql', ['query' => $query, 'variables' => ['license' => $license->id, 'rubric' => $enum, 'input' => $input]])
                ->assertOk()->assertJsonMissingPath('errors');
            $id = $response->json('data.upsertApplianceBrand.id');
            $slug = $response->json('data.upsertApplianceBrand.slug');
            $autoTag = Tag::where('target_type', 'site_brand')->where('target_id', $id)->sole();
            $this->assertSame('/'.$rubricSlug.'/'.$slug, app(BrandTags::class)->present(collect([$autoTag]), $license->fresh())->first()['href']);
            $this->assertNotContains('/'.$rubricSlug.'/'.$slug, app(SiteSearch::class)->paths($other));
            $ownPage = ($this->resolver)(null, ['slug' => '/'.$rubricSlug.'/'.$slug], $context, $this->createResolveInfo());
            $ownComponents = collect($ownPage['page']['componentsData'])->keyBy('type');
            $this->assertSame('Описание собственного бренда', $ownComponents['BrandAbout']['data']['description']);
            $this->assertSame('', $ownComponents[$prefix.'BrandHero']['data']['description']);
            $this->assertSame($typeTag->id, $ownComponents[$prefix.'BrandHero']['data']['tags'][0]['id']);
            $response = $this->postJson('/graphql', ['query' => $query, 'variables' => ['license' => $license->id, 'rubric' => $enum, 'input' => [...$input, 'id' => $id, 'value' => 'Переименованный бренд']]])
                ->assertOk()->assertJsonMissingPath('errors');
            $this->assertSame($slug, $response->json('data.upsertApplianceBrand.slug'));
            $this->assertSame($autoTag->id, Tag::where('target_type', 'site_brand')->where('target_id', $id)->sole()->id);
            app(ToggleCategory::class)(null, ['license_id' => $license->id, 'id' => $shared->id, 'is_enabled' => false], $context, $this->createResolveInfo());
            $this->assertNotContains('/'.$rubricSlug.'/'.$shared->slug, app(SiteSearch::class)->paths($license->fresh()));
            $this->assertContains('/'.$rubricSlug.'/'.$shared->slug, app(SiteSearch::class)->paths($other));
            app(DeleteApplianceBrand::class)(null, ['licenseId' => $license->id, 'rubric' => $rubricSlug, 'id' => $id], $context);
            $this->assertNull(app(BrandTags::class)->present(collect([$autoTag]), $license->fresh())->first()['href']);
            $this->assertNotContains('/'.$rubricSlug.'/'.$slug, app(SiteSearch::class)->paths($license->fresh()));
        }
    }

    public function test_brand_mutations_reject_cross_rubric_ids_and_tags(): void
    {
        $license = $this->createLicense();
        Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'santehnika', 'value' => 'Сантехника']);
        $context = $this->brandContext($license);
        $input = ['value' => 'Brand', 'description' => 'Описание', 'logo' => $this->brandLogo($license), 'tag_ids' => []];
        $brand = app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'input' => $input], $context);
        foreach ([UpsertApplianceBrand::class, DeleteApplianceBrand::class] as $mutation) {
            try {
                app($mutation)(null, ['licenseId' => $license->id, 'rubric' => 'santehnika', 'id' => $brand->id, 'input' => [...$input, 'id' => $brand->id]], $context);
                $this->fail('Cross-rubric mutation accepted');
            } catch (GraphQLException $exception) {
                $this->assertSame('NOT_FOUND', $exception->getErrorCode());
            }
        }
        $this->assertDatabaseHas('appliance_brands', ['id' => $brand->id, 'deleted_at' => null, 'rubric_slug' => 'bytovaya-tehnika']);
        $tag = Tag::create(['tag_group_id' => TagGroup::where('slug', 'appliance-type')->value('id'), 'name' => 'Холодильник', 'normalized_name' => 'холодильник']);
        $this->expectException(ValidationException::class);
        app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'rubric' => 'santehnika', 'input' => [...$input, 'tag_ids' => [$tag->id]]], $context);
    }

    public function test_shared_plumbing_brand_override_is_local_and_toggle_controls_new_brands(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other.example.com', 'template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'santehnika', 'value' => 'Сантехника']);
        $shared = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'slug' => 'grohe', 'value' => 'Grohe']);
        $context = $this->brandContext($license);
        $input = ['value' => 'Grohe Home', 'description' => 'Описание', 'logo' => $this->brandLogo($license), 'tag_ids' => []];
        app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'rubric' => 'santehnika', 'input' => [...$input, 'id' => $shared->id]], $context);
        $this->assertSame('Grohe', $shared->fresh()->value);
        $directory = app(ApplianceBrands::class);
        $this->assertSame('Grohe Home', $directory->entries($license, 'santehnika')->first()->value);
        $this->assertSame('Grohe', $directory->entries($other, 'santehnika')->first()->value);
        app(DeleteApplianceBrand::class)(null, ['licenseId' => $license->id, 'rubric' => 'santehnika', 'id' => $shared->id], $context);
        $this->assertCount(0, $directory->entries($license, 'santehnika'));
        $this->assertCount(1, $directory->entries($other, 'santehnika'));
        $brand = app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'rubric' => 'santehnika', 'input' => [...$input, 'value' => 'Новый']], $context);
        app(ToggleCategory::class)(null, ['license_id' => $license->id, 'id' => $brand->id, 'is_enabled' => false], $context, $this->createResolveInfo());
        $this->assertNotContains('/santehnika/'.$brand->slug, app(SiteSearch::class)->paths($license->fresh()));
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/santehnika/'.$brand->slug], $context, $this->createResolveInfo());
    }

    public function test_appliance_brand_crud_is_site_scoped_and_updates_render_and_search(): void
    {
        $license = $this->createLicense(['domain' => 'brand.example.com', 'template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other.example.com', 'template_id' => 1]);
        $tag = Tag::create(['tag_group_id' => TagGroup::where('slug', 'appliance-type')->value('id'), 'name' => 'Холодильники', 'normalized_name' => 'холодильники']);
        $context = $this->brandContext($license);
        $input = ['value' => 'Новый бренд', 'logo' => $this->brandLogo($license), 'description' => '<!--leget-rich-text:v1--><p><strong>Описание техники</strong></p>', 'tag_ids' => [$tag->id]];
        // Warm the directory cache before the write.
        ($this->resolver)(null, ['slug' => '/bytovaya-tehnika'], $context, $this->createResolveInfo());
        $brand = app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'input' => $input], $context);
        $this->assertSame('novyy-brend', $brand->slug);
        $this->assertSame([$tag->id], $brand->tags->modelKeys());
        $rendered = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/'.$brand->slug], $context, $this->createResolveInfo());
        $components = collect($rendered['page']['componentsData']);
        $this->assertSame($input['logo'], $components->firstWhere('type', 'ByttehnikaBrandHero')['data']['logo']);
        $this->assertSame($input['description'], $components->firstWhere('type', 'BrandAbout')['data']['description']);
        $this->assertSame('Холодильники', $components->firstWhere('type', 'ByttehnikaBrandHero')['data']['tags'][0]['name']);
        $this->assertContains('/bytovaya-tehnika/'.$brand->slug, app(SiteSearch::class)->paths($license));
        $this->assertNotContains('/bytovaya-tehnika/'.$brand->slug, app(SiteSearch::class)->paths($other));
        $directory = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika'], $context, $this->createResolveInfo());
        $this->assertCount(1, collect($directory['page']['componentsData'])->firstWhere('type', 'ByttehnikaSidebar')['data']['brands']);
        $renamed = app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'input' => [...$input, 'id' => $brand->id, 'value' => 'Другое имя', 'tag_ids' => []]], $context);
        $this->assertSame($brand->slug, $renamed->slug);
        $this->assertCount(0, $renamed->tags);
        app(DeleteApplianceBrand::class)(null, ['licenseId' => $license->id, 'id' => $brand->id], $context);
        $this->assertSoftDeleted('appliance_brands', ['id' => $brand->id]);
        $this->assertDatabaseHas('tags', ['id' => $tag->id]);
        $this->assertNotContains('/bytovaya-tehnika/'.$brand->slug, app(SiteSearch::class)->paths($license->fresh()));
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/'.$brand->slug], $context, $this->createResolveInfo());
    }

    public function test_shared_brand_edit_and_delete_do_not_change_other_sites(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['domain' => 'other.example.com', 'template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'slug' => 'bytovaya-tehnika', 'value' => 'Техника']);
        $shared = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'slug' => 'bosch', 'value' => 'Bosch']);
        $context = $this->brandContext($license);
        $input = ['id' => $shared->id, 'value' => 'Bosch Home', 'description' => 'Описание', 'logo' => $this->brandLogo($license), 'tag_ids' => []];
        $brand = app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'input' => $input], $context);
        $directory = app(ApplianceBrands::class);
        $this->assertSame('Bosch Home', $directory->entries($license)->first()->value);
        $this->assertSame($shared->id, $directory->entries($license)->first()->id);
        $this->assertSame('Bosch', $directory->entries($other)->first()->value);
        $this->assertSame('Bosch', $shared->fresh()->value);
        app(DeleteApplianceBrand::class)(null, ['licenseId' => $license->id, 'id' => $shared->id], $context);
        $this->assertCount(0, $directory->entries($license));
        $this->assertCount(1, $directory->entries($other));
        $this->assertSoftDeleted('appliance_brands', ['id' => $brand->id]);
    }

    public function test_appliance_brand_rejects_foreign_owner_tags_and_invalid_logo_without_partial_writes(): void
    {
        $license = $this->createLicense();
        $other = $this->createLicense(['domain' => 'other.example.com']);
        $context = $this->brandContext($license);
        $input = ['value' => 'Brand', 'description' => 'Description', 'logo' => $this->brandLogo($license), 'tag_ids' => []];
        foreach ([
            ['logo' => 'https://example.com/logo.png'],
            ['logo' => $this->brandLogo($other)],
            ['description' => '<!--leget-rich-text:v1--><p>&nbsp;</p>'],
            ['tag_ids' => [(string) Str::ulid()]],
        ] as $invalid) {
            try {
                app(UpsertApplianceBrand::class)(null, ['licenseId' => $license->id, 'input' => [...$input, ...$invalid]], $context);
                $this->fail('Invalid brand accepted');
            } catch (ValidationException) {
                $this->assertDatabaseCount('appliance_brands', 0);
            }
        }
        foreach ([UpsertApplianceBrand::class, DeleteApplianceBrand::class] as $mutation) {
            try {
                app($mutation)(null, ['licenseId' => $other->id, 'input' => $input, 'id' => (string) Str::ulid()], $context);
                $this->fail('Foreign license accepted');
            } catch (GraphQLException $error) {
                $this->assertSame('FORBIDDEN', $error->getErrorCode());
            }
        }
    }

    public function test_appliance_brand_graphql_contract_and_duplicate_name_validation(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $license = $this->createLicense();
        $input = ['value' => 'Brand', 'description' => 'Description', 'logo' => $this->brandLogo($license), 'tag_ids' => []];
        $query = 'mutation($license: ID!, $input: ApplianceBrandInput!) { upsertApplianceBrand(licenseId: $license, input: $input) { id slug value tags { id } } }';
        $payload = ['query' => $query, 'variables' => ['license' => $license->id, 'input' => $input]];
        $this->postJson('/graphql', $payload)->assertJsonStructure(['errors' => [['message']]]);
        $this->actingAs($license->user, 'api');
        $response = $this->postJson('/graphql', $payload)->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.upsertApplianceBrand.value', 'Brand');
        $this->postJson('/graphql', $payload)->assertJsonStructure(['errors' => [['message']]]);
        $this->assertDatabaseCount('appliance_brands', 1);
        $this->postJson('/graphql', ['query' => 'mutation($license: ID!, $id: ID!) { deleteApplianceBrand(licenseId: $license, id: $id) { id } }', 'variables' => ['license' => $license->id, 'id' => $response->json('data.upsertApplianceBrand.id')]])->assertOk()->assertJsonMissingPath('errors');
    }

    private function brandContext(License $license): GraphQLContext
    {
        $context = $this->createMock(GraphQLContext::class);
        $request = Request::create('/graphql', 'POST');
        $request->headers->set('X-Forwarded-Host', $license->domain);
        $context->method('request')->willReturn($request);
        $context->method('user')->willReturn($license->user);

        return $context;
    }

    private function brandLogo(License $license): string
    {
        Rubric::firstOrCreate(['slug' => 'bytovaya-tehnika'], ['key' => (string) Str::ulid(), 'value' => 'Техника']);
        Storage::fake('yandex');
        config(['filesystems.disks.yandex.endpoint' => 'https://storage.yandexcloud.net', 'filesystems.disks.yandex.bucket' => 'leget-main']);
        $key = 'brand-logos/'.md5($license->id).'/'.str_repeat('a', 40).'.png';
        Storage::disk('yandex')->put($key, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aSgAAAABJRU5ErkJggg=='));

        return 'https://storage.yandexcloud.net/leget-main/'.$key;
    }

    public function test_resolves_domain_from_x_forwarded_host_header(): void
    {
        $license = $this->createLicense(['domain' => 'forwarded.example.com']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'forwarded.example.com']);
        $result = ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());

        $this->assertSame('Test Site', $result['site']['name']);
    }

    public function test_falls_back_to_host_header_when_no_x_forwarded_host(): void
    {
        $license = $this->createLicense(['domain' => 'localhost']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/',
        ]);

        $context = $this->createContext(['Host' => 'localhost']);
        $result = ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());

        $this->assertSame('Test Site', $result['site']['name']);
    }

    public function test_x_forwarded_host_takes_priority_over_host(): void
    {
        $this->createLicense(['domain' => 'wrong.example.com']);
        $license = $this->createLicense(['domain' => 'correct.example.com']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/',
        ]);

        $context = $this->createContext([
            'X-Forwarded-Host' => 'correct.example.com',
            'Host' => 'wrong.example.com',
        ]);

        $result = ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());

        $this->assertSame($license->name, $result['site']['name']);
    }

    public function test_throws_site_not_found_for_unknown_domain(): void
    {
        $context = $this->createContext(['X-Forwarded-Host' => 'unknown.example.com']);

        $this->expectException(GraphQLException::class);
        $this->expectExceptionMessage('Site not found');

        try {
            ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());
        } catch (GraphQLException $e) {
            $this->assertSame('SITE_NOT_FOUND', $e->getErrorCode());
            throw $e;
        }
    }

    public function test_throws_site_suspended_when_is_active_false(): void
    {
        $this->createLicense([
            'domain' => 'inactive.example.com',
            'is_active' => false,
            'status' => 'active',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'inactive.example.com']);

        $this->expectException(GraphQLException::class);
        $this->expectExceptionMessage('Site is suspended');

        try {
            ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());
        } catch (GraphQLException $e) {
            $this->assertSame('SITE_SUSPENDED', $e->getErrorCode());
            throw $e;
        }
    }

    public function test_throws_site_suspended_when_status_is_suspended(): void
    {
        $this->createLicense([
            'domain' => 'suspended.example.com',
            'is_active' => true,
            'status' => 'suspended',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'suspended.example.com']);

        $this->expectException(GraphQLException::class);
        $this->expectExceptionMessage('Site is suspended');

        try {
            ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());
        } catch (GraphQLException $e) {
            $this->assertSame('SITE_SUSPENDED', $e->getErrorCode());
            throw $e;
        }
    }

    public function test_throws_page_not_found_for_missing_slug(): void
    {
        $this->createLicense(['domain' => 'valid.example.com']);

        $context = $this->createContext(['X-Forwarded-Host' => 'valid.example.com']);

        $this->expectException(GraphQLException::class);
        $this->expectExceptionMessage('Page not found');

        try {
            ($this->resolver)(null, ['slug' => '/nonexistent'], $context, $this->createResolveInfo());
        } catch (GraphQLException $e) {
            $this->assertSame('PAGE_NOT_FOUND', $e->getErrorCode());
            throw $e;
        }
    }

    public function test_privacy_policy_is_available_for_all_templates_and_keeps_company_data_isolated(): void
    {
        foreach ([1, 2, 3] as $templateId) {
            $first = $this->createLicense(['template_id' => $templateId, 'domain' => "first-{$templateId}.example.com"]);
            $second = $this->createLicense(['template_id' => $templateId, 'domain' => "second-{$templateId}.example.com"]);
            $firstContext = $this->createContext(['X-Forwarded-Host' => $first->domain]);
            $firstContext->method('user')->willReturn(User::findOrFail($first->user_id));
            $secondContext = $this->createContext(['X-Forwarded-Host' => $second->domain]);
            $secondContext->method('user')->willReturn(User::findOrFail($second->user_id));

            $before = ($this->resolver)(null, ['slug' => '/privacy'], $firstContext, $this->createResolveInfo());
            $initial = collect($before['page']['componentsData'])->firstWhere('type', 'PrivacyPolicy');
            $this->assertNotNull($initial);
            $this->assertSame('', $initial['data']['operatorName']);
            $this->assertSame(0, PageComponent::where('license_id', $first->id)->where('type', 'PrivacyPolicy')->count());

            $values = array_merge($initial['data'], ['operatorName' => "Компания {$templateId}", 'email' => "privacy-{$templateId}@example.com", 'retentionDetails' => 'До завершения рассмотрения обращения']);
            (app(UpsertPageComponent::class))(null, [
                'page_id' => 'slug:/privacy', 'license_id' => $first->id,
                'type' => 'PrivacyPolicy', 'data' => $values,
            ], $firstContext, $this->createResolveInfo());

            $saved = ($this->resolver)(null, ['slug' => '/privacy'], $firstContext, $this->createResolveInfo());
            $own = collect($saved['page']['componentsData'])->firstWhere('type', 'PrivacyPolicy');
            $this->assertSame($values['operatorName'], $own['data']['operatorName']);
            $this->assertSame($values['email'], $own['data']['email']);
            $this->assertSame($values['retentionDetails'], $own['data']['retentionDetails']);
            $this->assertArrayHasKey('crossBorderDetails', $own['data']);

            $other = ($this->resolver)(null, ['slug' => '/privacy'], $secondContext, $this->createResolveInfo());
            $untouched = collect($other['page']['componentsData'])->firstWhere('type', 'PrivacyPolicy');
            $this->assertSame('', $untouched['data']['operatorName']);
            $this->assertSame('', $untouched['data']['email']);

            try {
                (app(UpsertPageComponent::class))(null, [
                    'page_id' => 'slug:/privacy', 'license_id' => $first->id,
                    'type' => 'PrivacyPolicy', 'data' => ['operatorName' => 'Чужая компания'],
                ], $secondContext, $this->createResolveInfo());
                $this->fail('Another site owner must not edit this policy.');
            } catch (GraphQLException $error) {
                $this->assertSame('AUTHORIZATION', $error->getErrorCode());
            }
            $this->assertSame($values['operatorName'], PageComponent::where('license_id', $first->id)->where('type', 'PrivacyPolicy')->firstOrFail()->data['operatorName']);
        }
    }

    public function test_returns_correct_response_structure(): void
    {
        $license = $this->createLicense([
            'domain' => 'site.example.com',
            'name' => 'My Site',
            'meta_description' => 'My site description',
        ]);

        $componentsData = [
            ['type' => 'Hero', 'data' => ['title' => 'Welcome']],
            ['type' => 'Text', 'data' => ['content' => 'Hello world']],
        ];

        $page = Page::create([
            'license_id' => $license->id,
            'slug' => '/about',
        ]);

        $dbComponents = [];
        foreach ($componentsData as $i => $component) {
            $dbComponents[] = PageComponent::create([
                'page_id' => $page->id,
                'license_id' => $license->id,
                'type' => $component['type'],
                'data' => $component['data'],
                'is_active' => true,
                'sort_order' => $i,
            ]);
        }

        $context = $this->createContext(['X-Forwarded-Host' => 'site.example.com']);
        $result = ($this->resolver)(null, ['slug' => '/about'], $context, $this->createResolveInfo());

        $this->assertArrayHasKey('site', $result);
        $this->assertArrayHasKey('page', $result);

        $this->assertSame('My Site', $result['site']['name']);
        $this->assertSame('My site description', $result['site']['metaDescription']);
        $this->assertSame((string) $license->user_id, $result['site']['ownerId']);

        $this->assertSame('/about', $result['page']['slug']);

        $expectedComponents = [
            [
                'id' => $dbComponents[0]->id,
                'type' => 'Hero',
                'catalog' => null,
                'data' => [
                    'title' => 'Welcome',
                    '_componentId' => $dbComponents[0]->id,
                ],
            ],
            [
                'id' => $dbComponents[1]->id,
                'type' => 'Text',
                'catalog' => null,
                'data' => [
                    'content' => 'Hello world',
                    '_componentId' => $dbComponents[1]->id,
                ],
            ],
        ];
        $this->assertSame($expectedComponents, $result['page']['componentsData']);
    }

    public function test_promo1_about_fills_the_legacy_mission_placeholder_only(): void
    {
        $placeholder = [
            'text1' => '',
            'text2' => '',
            'text3' => '',
            'title' => 'Наша миссия',
            'imageUrl' => '',
            'theme' => 'dark',
        ];
        $defaults = collect(config('templates.1.pages')['/about'])->firstWhere('type', 'Mission')['defaults'];
        $custom = array_replace($placeholder, ['text1' => 'Текст владельца', 'imageUrl' => null]);

        foreach ([
            'placeholder' => [$placeholder, array_replace($placeholder, $defaults)],
            'custom' => [$custom, $custom],
        ] as $site => [$savedData, $expected]) {
            $license = $this->createLicense(['template_id' => 1, 'domain' => $site.'.test']);
            $page = Page::create(['license_id' => $license->id, 'slug' => '/about']);
            $mission = PageComponent::create([
                'license_id' => $license->id,
                'page_id' => $page->id,
                'type' => 'Mission',
                'data' => $savedData,
                'is_active' => true,
            ]);
            $result = ($this->resolver)(null, ['slug' => '/about'],
                $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());
            $block = collect($result['page']['componentsData'])->firstWhere('type', 'Mission');

            $this->assertSame($expected + ['_componentId' => $mission->id], $block['data']);
            $this->assertSame($savedData, $mission->fresh()->data);
        }
    }

    public function test_initial_response_contains_catalog_for_saved_and_virtual_components(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $page = Page::create(['license_id' => $license->id, 'slug' => '/bytovaya-tehnika']);
        $saved = PageComponent::create([
            'page_id' => $page->id,
            'license_id' => $license->id,
            'type' => 'ByttehnikaBenefits',
            'data' => ['title' => 'Saved title'],
            'is_active' => true,
        ]);
        $benefits = $this->createCatalogComponent(1, '/bytovaya-tehnika', 8, 'ByttehnikaBenefits', 2);
        $cta = $this->createCatalogComponent(1, '/bytovaya-tehnika', 8, 'ByttehnikaCTA', 3);
        // Одинаковый type на другой странице/в другом шаблоне не должен подменить артикул.
        $this->createCatalogComponent(1, '/about', 9, 'ByttehnikaBenefits', 1);
        $this->createCatalogComponent(2, '/bytovaya-tehnika', 5, 'ByttehnikaBenefits', 1);

        $result = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika'],
            $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());
        $blocks = collect($result['page']['componentsData'])->keyBy('type');

        $this->assertSame($benefits, $blocks['ByttehnikaBenefits']['catalog']);
        $this->assertSame($cta, $blocks['ByttehnikaCTA']['catalog']);
        $this->assertSame((string) $saved->id, $blocks['ByttehnikaBenefits']['id']);
        $this->assertNull($blocks['ByttehnikaCTA']['id']);
        $this->assertNull($blocks['ByttehnikaSidebar']['catalog']);
        $this->assertSame('Saved title', $blocks['ByttehnikaBenefits']['data']['title']);
        $this->assertArrayNotHasKey('catalog', $blocks['ByttehnikaBenefits']['data']);
        $this->assertSame(['title' => 'Saved title'], $saved->fresh()->data);

        $cached = Cache::tags(["license:{$license->id}"])->get($this->renderCacheKey($license->id, '/bytovaya-tehnika'));
        $this->assertSame($result, $cached);
    }

    public function test_dynamic_brand_uses_template_slug_for_catalog_articles(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $this->createBrand([
            'slug' => 'bosch',
            'value' => 'Bosch',
            'description' => 'Краткое описание Bosch',
            'full_description' => '<!--leget-rich-text:v1--><p>Полное описание Bosch</p>',
            'logo' => 'https://storage.yandexcloud.net/leget-main/templates/promo-1/bosch-logo.webp',
        ]);
        $expected = $this->createCatalogComponent(1, '/bytovaya-tehnika/{brand}', 28, 'ByttehnikaBrandHero', 1);

        $result = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'],
            $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());

        $components = collect($result['page']['componentsData']);
        $hero = $components->firstWhere('type', 'ByttehnikaBrandHero');
        $this->assertSame($expected, $hero['catalog']);
        $this->assertSame(
            'https://storage.yandexcloud.net/leget-main/templates/promo-1/bosch-logo.webp',
            $hero['data']['logo'],
        );
        $this->assertSame('Краткое описание Bosch', $hero['data']['description']);
        $this->assertSame(
            '<!--leget-rich-text:v1--><p>Полное описание Bosch</p>',
            $components->firstWhere('type', 'BrandAbout')['data']['description'],
        );
    }

    public function test_saved_order_is_rendered_for_guests_and_preserves_dynamic_data(): void
    {
        Schema::table('pages', fn (Blueprint $table) => $table->json('component_order')->nullable());
        $license = $this->createLicense(['template_id' => 1]);
        $this->createBrand(['slug' => 'bosch', 'value' => 'Bosch']);
        $expected = $this->createCatalogComponent(1, '/bytovaya-tehnika/{brand}', 28, 'ByttehnikaBrandHero', 1);
        $context = $this->createContext(['X-Forwarded-Host' => $license->domain]);
        $before = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'], $context, $this->createResolveInfo());
        $types = array_values(array_filter(array_column($before['page']['componentsData'], 'type'), fn ($type) => $type !== 'Footer'));
        $ownerContext = $this->createMock(GraphQLContext::class);
        $ownerContext->method('user')->willReturn(User::findOrFail($license->user_id));
        $order = app(MovePageComponent::class)(null, [
            'license_id' => $license->id, 'page_id' => 'slug:/bytovaya-tehnika/bosch',
            'type' => $types[1], 'direction' => 'up',
        ], $ownerContext, $this->createResolveInfo());
        $after = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'], $context, $this->createResolveInfo());
        $this->assertSame($order, array_values(array_filter(array_column($after['page']['componentsData'], 'type'), fn ($type) => $type !== 'Footer')));
        $hero = collect($after['page']['componentsData'])->firstWhere('type', 'ByttehnikaBrandHero');
        $this->assertSame('Bosch', $hero['data']['title']);
        $this->assertSame($expected, $hero['catalog']);
        $this->assertDatabaseCount('page_components', 0);
    }

    private function createCatalogComponent(int $templateId, string $slug, int $pageNumber, string $type, int $number): array
    {
        $page = TemplatePage::firstOrCreate(
            ['template_id' => $templateId, 'slug' => $slug],
            ['page_number' => $pageNumber],
        );
        $component = Component::create([
            'template_id' => $templateId,
            'page_id' => $page->id,
            'type' => $type,
            'component_number' => $number,
        ]);
        $article = "{$templateId}.{$pageNumber}.{$number}";
        $variants = [];
        foreach ([1, 2] as $version) {
            ComponentVariant::create([
                'component_id' => $component->id,
                'version' => $version,
                'article' => "{$article}.{$version}",
                'status' => $version === 1 ? 'legacy' : 'active',
            ]);
            $variants[] = ['version' => $version, 'article' => "{$article}.{$version}"];
        }

        return ['article' => $article, 'variants' => $variants];
    }

    /**
     * The client decides whether to draw the editing UI, because this response is
     * cached once for every visitor and fetched without a token — the server cannot
     * answer "is this you", only "the owner is this one". Ownership of the write
     * path stays server-side (see UpsertPageComponent).
     */
    public function test_returns_license_owner_id_for_the_client_side_ownership_check(): void
    {
        $license = $this->createLicense(['domain' => 'owner.example.com']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/about',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'owner.example.com']);
        $result = ($this->resolver)(null, ['slug' => '/about'], $context, $this->createResolveInfo());

        $this->assertSame((string) $license->user_id, $result['site']['ownerId']);
        $this->assertNotSame('', $result['site']['ownerId']);
    }

    public function test_template_definition_order_wins_over_legacy_component_sort_order(): void
    {
        $license = $this->createLicense([
            'domain' => 'ordered.example.com',
            'template_id' => 1,
        ]);

        $page = Page::create([
            'license_id' => $license->id,
            'slug' => '/mebel',
        ]);

        // Legacy rows could retain the old default sort_order=0 after being edited.
        PageComponent::create([
            'page_id' => $page->id,
            'license_id' => $license->id,
            'type' => 'MebelProcess',
            'data' => ['title' => 'Как мы работаем'],
            'is_active' => true,
            'sort_order' => 0,
        ]);

        $components = app(TemplateService::class)->getMergedPageComponents($license->id, $page, '/mebel');
        $types = $components->pluck('type')->all();

        $this->assertSame([
            'MebelSidebar',
            'MebelHero',
            'MebelBenefits',
            'MebelSolutions',
            'MebelProcess',
            'MebelCTA',
        ], $types);
    }

    public function test_dynamic_category_data_overrides_category_hero_defaults(): void
    {
        $license = $this->createLicense([
            'domain' => 'category.example.com',
            'template_id' => 1,
        ]);

        $rubric = Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Мебель',
            'slug' => 'mebel',
        ]);

        Category::create([
            'key' => (string) Str::ulid(),
            'rubric_id' => $rubric->id,
            'value' => 'Кухни',
            'slug' => 'kitchens',
            'description' => 'Кухни по индивидуальным размерам',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'category.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/mebel/kitchens'],
            $context,
            $this->createResolveInfo()
        );

        $hero = collect($result['page']['componentsData'])->firstWhere('type', 'MebelCategoryHero');

        $this->assertNotNull($hero);
        $this->assertSame('Кухни', $hero['data']['title']);
        $this->assertSame('Кухни по индивидуальным размерам', $hero['data']['description']);
        $this->assertSame('kitchens', $hero['data']['categorySlug']);
    }

    /**
     * Бренды сайдбара бытовой техники — тот же справочник, что категории
     * мебели: строки `categories` рубрики «bytovaya-tehnika». Справочник
     * побеждает статику блока, а выключенный бренд едет в выдачу со своим
     * флагом — прячет его фронт, иначе владелец сайта не смог бы вернуть
     * пункт обратно.
     */
    public function test_byttehnika_sidebar_brands_come_from_the_rubric_directory(): void
    {
        $license = $this->createLicense([
            'domain' => 'brands.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand(['value' => 'Miele', 'slug' => 'miele', 'sort_order' => 10]);
        $this->createBrand([
            'value' => 'Whirlpool',
            'slug' => 'whirlpool',
            'sort_order' => 20,
            'is_enabled' => false,
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'brands.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika'],
            $context,
            $this->createResolveInfo()
        );

        $sidebar = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaSidebar');

        $this->assertNotNull($sidebar);
        $this->assertSame(['Miele', 'Whirlpool'], array_column($sidebar['data']['brands'], 'value'));
        $this->assertTrue($sidebar['data']['brands'][0]['is_enabled']);
        $this->assertFalse($sidebar['data']['brands'][1]['is_enabled']);
        $this->assertNotEmpty($sidebar['data']['brands'][0]['id']);
        $cards = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaBrands');
        $this->assertNotNull($cards);
        $this->assertSame($sidebar['data']['brands'], $cards['data']['brands']);
    }

    /** Пустой справочник не возвращает ссылки из старых defaults. */
    public function test_byttehnika_sidebar_is_empty_without_directory(): void
    {
        $license = $this->createLicense([
            'domain' => 'no-brands.example.com',
            'template_id' => 1,
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'no-brands.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika'],
            $context,
            $this->createResolveInfo()
        );

        $sidebar = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaSidebar');

        $this->assertNotNull($sidebar);
        $this->assertSame([], $sidebar['data']['brands']);
        $cards = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaBrands');
        $this->assertNotNull($cards);
        $this->assertSame([], $cards['data']['brands']);
    }

    public function test_brand_cards_replace_saved_list_and_follow_site_visibility(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $page = Page::create(['license_id' => $license->id, 'slug' => '/bytovaya-tehnika']);
        PageComponent::create([
            'license_id' => $license->id,
            'page_id' => $page->id,
            'type' => 'ByttehnikaBrands',
            'is_active' => true,
            'sort_order' => 2,
            'data' => ['title' => 'Наши бренды', 'brands' => [['title' => 'Старый бренд', 'slug' => 'old-brand']]],
        ]);
        for ($i = 14; $i >= 1; $i--) {
            $this->createBrand(['value' => "Brand {$i}", 'slug' => "brand-{$i}", 'sort_order' => $i]);
        }
        $hidden = Category::where('slug', 'brand-1')->firstOrFail();
        $license->catalog_settings = ['categories' => [$hidden->id => false]];
        $license->save();

        $result = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika'], $this->createContext([
            'X-Forwarded-Host' => $license->domain,
        ]), $this->createResolveInfo());
        $components = collect($result['page']['componentsData']);
        $sidebar = $components->firstWhere('type', 'ByttehnikaSidebar')['data']['brands'];
        $cards = $components->firstWhere('type', 'ByttehnikaBrands')['data'];

        $this->assertSame('Наши бренды', $cards['title']);
        $this->assertSame($sidebar, $cards['brands']);
        $this->assertCount(14, $cards['brands']);
        $this->assertSame(array_map(fn ($i) => "brand-{$i}", range(1, 14)), array_column($cards['brands'], 'slug'));
        $this->assertFalse($cards['brands'][0]['is_enabled']);
        $this->assertCount(13, array_filter($cards['brands'], fn ($brand) => $brand['is_enabled']));
    }

    public function test_all_catalog_sidebars_have_site_scoped_visibility(): void
    {
        DB::table('tag_groups')->insertOrIgnore([
            ['slug' => 'lighting-brand', 'name' => 'Бренд освещения', 'sort_order' => 9],
            ['slug' => 'door-brand', 'name' => 'Бренд дверей', 'sort_order' => 11],
            ['slug' => 'window-brand', 'name' => 'Бренд окон', 'sort_order' => 13],
        ]);
        $first = $this->createLicense(['domain' => 'first.example.com', 'template_id' => 1]);
        $second = $this->createLicense(['domain' => 'second.example.com', 'template_id' => 1]);
        // Separate sites of the SAME owner must also remain independent.
        $second->user_id = $first->user_id;
        $second->save();

        foreach (CatalogVisibility::SIDEBARS as $type => [$rubricSlug, $itemsKey]) {
            $rubric = Rubric::create([
                'key' => (string) Str::ulid(), 'slug' => $rubricSlug, 'value' => $rubricSlug,
            ]);
            $entry = Category::create([
                'key' => (string) Str::ulid(), 'rubric_id' => $rubric->id,
                'value' => 'Entry', 'slug' => $rubricSlug.'-entry', 'is_enabled' => true,
            ]);
            $ownerContext = $this->createContext();
            $ownerContext->method('user')->willReturn($first->user);

            // Prime both caches, then mutate only the first site.
            foreach ([$first, $second] as $site) {
                ($this->resolver)(null, ['slug' => '/'.$rubricSlug],
                    $this->createContext(['Host' => $site->domain]), $this->createResolveInfo());
            }
            app(ToggleCategory::class)(null, [
                'id' => $entry->id, 'license_id' => $first->id, 'is_enabled' => false,
            ], $ownerContext, $this->createResolveInfo());

            foreach ([$first, $second] as $site) {
                $result = ($this->resolver)(null, ['slug' => '/'.$rubricSlug],
                    $this->createContext(['Host' => $site->domain]), $this->createResolveInfo());
                $sidebar = collect($result['page']['componentsData'])->firstWhere('type', $type);
                $this->assertSame($entry->id, $sidebar['data'][$itemsKey][0]['id']);
                $this->assertSame($site->id === $second->id, $sidebar['data'][$itemsKey][0]['is_enabled']);
                if (isset(ApplianceBrands::RUBRICS[$rubricSlug])) {
                    $cardsType = str_replace('Sidebar', 'Brands', $type);
                    $cards = collect($result['page']['componentsData'])->firstWhere('type', $cardsType);
                    $this->assertSame($sidebar['data']['brands'], $cards['data']['brands']);
                }
            }
            $this->assertTrue($entry->fresh()->is_enabled);
        }
        $this->assertCount(count(CatalogVisibility::SIDEBARS), $first->fresh()->catalog_settings['categories']);
    }

    public function test_cached_brand_url_is_blocked_only_on_the_site_that_disabled_it(): void
    {
        $first = $this->createLicense(['domain' => 'off.example.com', 'template_id' => 1]);
        $second = $this->createLicense(['domain' => 'on.example.com', 'template_id' => 1]);
        $brand = $this->createBrand();
        $render = fn (License $site) => ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'],
            $this->createContext(['Host' => $site->domain]), $this->createResolveInfo());
        $render($first);
        $render($second);
        $context = $this->createContext();
        $context->method('user')->willReturn($first->user);
        app(ToggleCategory::class)(null, [
            'id' => $brand->id, 'license_id' => $first->id, 'is_enabled' => false,
        ], $context, $this->createResolveInfo());
        $this->assertSame('/bytovaya-tehnika/bosch', $render($second)['page']['requestedSlug']);
        $this->expectException(GraphQLException::class);
        $render($first);
    }

    public function test_saved_concrete_brand_page_does_not_bypass_visibility(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $brand = $this->createBrand();
        $license->catalog_settings = ['categories' => [$brand->id => false]];
        $license->save();
        Page::create(['license_id' => $license->id, 'slug' => '/bytovaya-tehnika/bosch']);
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'],
            $this->createContext(['Host' => $license->domain]), $this->createResolveInfo());
    }

    public function test_site_can_enable_a_legacy_disabled_brand(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $brand = $this->createBrand(['is_enabled' => false]);
        $license->catalog_settings = ['categories' => [$brand->id => true]];
        $license->save();
        $result = ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'],
            $this->createContext(['Host' => $license->domain]), $this->createResolveInfo());
        $this->assertSame('/bytovaya-tehnika/bosch', $result['page']['requestedSlug']);
    }

    public function test_inactive_brand_cannot_be_published_by_a_site_override(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $brand = $this->createBrand(['is_active' => false]);
        $license->catalog_settings = ['categories' => [$brand->id => true]];
        $license->save();
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/bytovaya-tehnika/bosch'],
            $this->createContext(['Host' => $license->domain]), $this->createResolveInfo());
    }

    public function test_disabled_furniture_is_excluded_from_only_its_sites_projects_feed(): void
    {
        $first = $this->createLicense(['domain' => 'feed-off.example.com', 'template_id' => 1]);
        $second = $this->createLicense(['domain' => 'feed-on.example.com', 'template_id' => 1]);
        $category = $this->createMebelCategory();
        $this->createProject($category, ['value' => 'Project', 'slug' => 'project']);
        $first->catalog_settings = ['categories' => [$category->id => false]];
        $first->save();
        $this->assertSame(0, $this->renderProjectsPage($first, $first->domain)['hero']['total']);
        $this->assertSame(1, $this->renderProjectsPage($second, $second->domain)['hero']['total']);
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/mebel/kitchens/project'],
            $this->createContext(['Host' => $first->domain]), $this->createResolveInfo());
    }

    public function test_project_cannot_be_opened_under_another_furniture_category(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $first = $this->createMebelCategory();
        $this->createMebelCategory(['slug' => 'other']);
        $this->createProject($first, ['value' => 'Project', 'slug' => 'project']);
        $this->expectException(GraphQLException::class);
        ($this->resolver)(null, ['slug' => '/mebel/other/project'],
            $this->createContext(['Host' => $license->domain]), $this->createResolveInfo());
    }

    /**
     * Страница бренда собирается по шаблону `/bytovaya-tehnika/{brand}`:
     * состав блоков берётся из конфига, а заголовок и описание шапки —
     * из строки справочника.
     */
    public function test_brand_slug_resolves_to_the_brand_page_template(): void
    {
        $license = $this->createLicense([
            'domain' => 'brand-page.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand([
            'value' => 'Miele',
            'slug' => 'miele',
            'description' => 'Техника Miele: встраиваемые духовые шкафы и посудомоечные машины.',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'brand-page.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika/miele'],
            $context,
            $this->createResolveInfo()
        );

        // Глобальные блоки (футер) дописываются после блоков страницы — сверяем
        // только состав самой страницы.
        $types = collect($result['page']['componentsData'])->pluck('type')->take(5)->all();
        $this->assertSame(
            ['ByttehnikaSidebar', 'ByttehnikaBrandHero', 'BrandAbout', 'ByttehnikaBenefits', 'ByttehnikaCTA'],
            $types
        );

        $hero = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaBrandHero');
        $this->assertSame('Miele', $hero['data']['title']);
        $this->assertSame(
            'Техника Miele: встраиваемые духовые шкафы и посудомоечные машины.',
            $hero['data']['description']
        );
        $this->assertSame('miele', $hero['data']['brandSlug']);

        // Сайдбар подсвечивает открытый бренд.
        $sidebar = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaSidebar');
        $this->assertSame('miele', $sidebar['data']['activeSlug']);
    }

    /** Пустое описание в справочнике не затирает текст из defaults шаблона. */
    public function test_brand_without_description_keeps_the_template_text(): void
    {
        $license = $this->createLicense([
            'domain' => 'brand-empty.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand(['value' => 'Miele', 'slug' => 'miele', 'description' => null]);

        $context = $this->createContext(['X-Forwarded-Host' => 'brand-empty.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika/miele'],
            $context,
            $this->createResolveInfo()
        );

        $hero = collect($result['page']['componentsData'])->firstWhere('type', 'ByttehnikaBrandHero');

        $this->assertSame('Miele', $hero['data']['title']);
        $this->assertNotEmpty($hero['data']['description']);
    }

    /**
     * Slug категорий уникален на все рубрики сразу, поэтому маршрут бренда
     * обязан проверять рубрику: иначе категория мебели открылась бы страницей
     * бренда бытовой техники.
     */
    public function test_brand_route_ignores_categories_of_other_rubrics(): void
    {
        $license = $this->createLicense([
            'domain' => 'brand-foreign.example.com',
            'template_id' => 1,
        ]);

        $this->createMebelCategory(['value' => 'Кухни', 'slug' => 'kuhni']);

        $this->expectException(GraphQLException::class);

        ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika/kuhni'],
            $this->createContext(['X-Forwarded-Host' => 'brand-foreign.example.com']),
            $this->createResolveInfo()
        );
    }

    /** Выключенный бренд страницы не имеет — ссылка на него ведёт в 404. */
    public function test_disabled_brand_has_no_page(): void
    {
        $license = $this->createLicense([
            'domain' => 'brand-off.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand(['value' => 'Miele', 'slug' => 'miele', 'is_enabled' => false]);

        $this->expectException(GraphQLException::class);

        ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika/miele'],
            $this->createContext(['X-Forwarded-Host' => 'brand-off.example.com']),
            $this->createResolveInfo()
        );
    }

    /**
     * Страница `/projects` делится надвое: последняя работа уходит в шапку,
     * все остальные — в ленту. Порядок задаёт дата СОЗДАНИЯ карточки.
     */
    public function test_shared_project_visibility_is_site_scoped_reversible_and_updates_cached_surfaces(): void
    {
        $first = $this->createLicense(['template_id' => 1]);
        $second = $this->createLicense(['template_id' => 1, 'domain' => 'second.example.com']);
        $second->user_id = $first->user_id;
        $second->save();
        $category = $this->createMebelCategory();
        $shared = $this->createProject($category, ['value' => 'Уникальная кухня', 'slug' => 'shared']);
        $own = $this->createProject($category, ['value' => 'Своя кухня', 'slug' => 'own', 'license_id' => $first->id]);
        $sharedAttributes = $shared->fresh()->getAttributes();
        $first->catalog_settings = ['categories' => [$category->id => true], 'other' => ['preserve' => true]];
        $first->save();
        // A saved page must not bypass the visibility gate.
        Page::create(['license_id' => $first->id, 'slug' => '/mebel/kitchens/shared']);
        $owner = $this->createContext();
        $owner->method('user')->willReturn($first->user);
        $mutation = app(SetSharedProjectVisibility::class);
        $hidden = app(HiddenSharedProjects::class);
        Cache::put('unrelated-site-cache', 'preserve');

        // Prime the public caches, hide twice (lost response retry), then restore twice.
        foreach ([true, false, false, true, true] as $visible) {
            $mutation(null, ['id' => $shared->id, 'licenseId' => $first->id, 'isVisible' => $visible], $owner);
            $this->assertSame($sharedAttributes, $shared->fresh()->getAttributes());
            $this->assertSame(true, $first->fresh()->catalog_settings['categories'][$category->id]);
            $this->assertSame(['preserve' => true], $first->fresh()->catalog_settings['other']);
            $this->assertSame('preserve', Cache::get('unrelated-site-cache'));
            $this->assertCount($visible ? 0 : 1, $hidden(null, ['licenseId' => $first->id, 'categoryId' => $category->id], $owner));
            $this->assertCount(0, $hidden(null, ['licenseId' => $second->id, 'categoryId' => $category->id], $owner));

            foreach ([$first, $second] as $site) {
                $expected = $visible || $site->id === $second->id;
                $context = $this->createContext(['Host' => $site->domain]);
                $render = fn ($path) => ($this->resolver)(null, ['slug' => $path], $context, $this->createResolveInfo());
                $grid = collect($render('/mebel/kitchens')['page']['componentsData'])->firstWhere('type', 'MebelProjectsGrid')['data'];
                $this->assertSame($category->id, $grid['categoryId']);
                $this->assertSame($expected, collect($grid['projects'])->contains('id', $shared->id));
                $favorites = collect($render('/favorites')['page']['componentsData'])->firstWhere('type', 'FavoritesPage')['data']['projects'];
                $this->assertSame($expected, collect($favorites)->contains('id', $shared->id));
                $feed = $this->renderProjectsPage($site, $site->domain);
                $feedIds = array_merge(array_column($feed['feed']['projects'], 'id'), [$feed['hero']['latest']['id'] ?? null]);
                $this->assertSame($expected, in_array($shared->id, $feedIds, true));
                $this->assertSame($expected, in_array('/mebel/kitchens/shared', app(PublicSitePages::class)->paths($site->fresh()), true));
                $search = app(SearchSite::class)(null, ['query' => 'Уникальная'], $context, $this->createResolveInfo());
                $this->assertSame($expected, in_array('/mebel/kitchens/shared', array_column($search['items'], 'url'), true));
                if ($expected) {
                    $hero = collect($render('/mebel/kitchens/shared')['page']['componentsData'])->firstWhere('type', 'MebelProjectHero');
                    $this->assertTrue($hero['data']['project']['can_hide']);
                    $this->assertFalse($hero['data']['project']['can_delete']);
                } else {
                    try {
                        $render('/mebel/kitchens/shared');
                        $this->fail('Hidden project route must return not found, including saved pages');
                    } catch (GraphQLException $error) {
                        $this->assertSame('Page not found', $error->getMessage());
                    }
                }
            }
            $ownPage = ($this->resolver)(null, ['slug' => '/mebel/kitchens/own'], $this->createContext(['Host' => $first->domain]), $this->createResolveInfo());
            $similar = collect($ownPage['page']['componentsData'])->firstWhere('type', 'MebelProjectSimilar')['data']['projects'];
            $this->assertSame($visible, collect($similar)->contains('id', $shared->id));
        }
    }

    public function test_shared_visibility_graphql_requires_owner_and_rejects_non_shared_or_invalid_projects(): void
    {
        config(['lighthouse.schema_cache.enable' => false]);
        $site = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['template_id' => 1, 'domain' => 'other.example.com']);
        $category = $this->createMebelCategory();
        $shared = $this->createProject($category, ['value' => 'Общая', 'slug' => 'shared']);
        $own = $this->createProject($category, ['value' => 'Своя', 'slug' => 'own', 'license_id' => $site->id]);
        $foreign = $this->createProject($category, ['value' => 'Чужая', 'slug' => 'foreign', 'license_id' => $other->id]);
        $inactive = $this->createProject($category, ['value' => 'Неактивная', 'slug' => 'inactive', 'is_active' => false]);
        $deleted = $this->createProject($category, ['value' => 'Удалённая', 'slug' => 'deleted']);
        $deleted->delete();
        $query = 'mutation Visibility($id: ID!, $licenseId: ID!, $isVisible: Boolean!) { setSharedProjectVisibility(id: $id, licenseId: $licenseId, isVisible: $isVisible) { id isVisible } }';
        $variables = ['id' => $shared->id, 'licenseId' => $site->id, 'isVisible' => false];
        $list = ['query' => 'query Hidden($licenseId: ID!, $categoryId: ID!) { hiddenSharedProjects(licenseId: $licenseId, categoryId: $categoryId) { id value } }',
            'variables' => ['licenseId' => $site->id, 'categoryId' => $category->id]];
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
        $this->postJson('/graphql', $list)->assertJsonStructure(['errors']);
        $this->actingAs($other->user, 'api');
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonStructure(['errors']);
        $this->postJson('/graphql', $list)->assertJsonStructure(['errors']);
        $this->assertNull($site->fresh()->catalog_settings);
        $this->actingAs($site->user, 'api');
        foreach ([$own->id, $foreign->id, $inactive->id, $deleted->id, (string) Str::ulid(), 'invalid'] as $id) {
            $this->postJson('/graphql', ['query' => $query, 'variables' => array_merge($variables, ['id' => $id])])->assertJsonStructure(['errors']);
            $this->assertNull($site->fresh()->catalog_settings);
        }
        $this->postJson('/graphql', compact('query', 'variables'))->assertJsonMissingPath('errors')
            ->assertJsonPath('data.setSharedProjectVisibility.id', $shared->id)->assertJsonPath('data.setSharedProjectVisibility.isVisible', false);
        $this->postJson('/graphql', $list)->assertJsonMissingPath('errors')->assertJsonPath('data.hiddenSharedProjects.0.id', $shared->id);
        $list['variables']['categoryId'] = (string) Str::ulid();
        $this->postJson('/graphql', $list)->assertJsonMissingPath('errors')->assertJsonPath('data.hiddenSharedProjects', []);
    }

    public function test_latest_project_goes_to_hero_and_the_rest_to_the_feed(): void
    {
        $license = $this->createLicense([
            'domain' => 'feed.example.com',
            'template_id' => 1,
        ]);

        $category = $this->createMebelCategory();

        $this->createProject($category, [
            'value' => 'Заведена раньше всех',
            'slug' => 'ranshe-vseh',
            'created_at' => '2026-01-10 10:00:00',
        ]);
        $this->createProject($category, [
            'value' => 'Заведена в середине',
            'slug' => 'v-seredine',
            'created_at' => '2026-02-15 10:00:00',
        ]);
        $this->createProject($category, [
            'value' => 'Заведена последней',
            'slug' => 'poslednyaya',
            'created_at' => '2026-03-20 10:00:00',
        ]);
        $this->createProject($category, [
            'value' => 'Снята с публикации',
            'slug' => 'snyata-s-publikacii',
            'created_at' => '2026-04-01 10:00:00',
            'is_active' => false,
        ]);

        $page = $this->renderProjectsPage($license, 'feed.example.com');

        $this->assertSame('Заведена последней', $page['hero']['latest']['value']);
        $this->assertSame(
            ['Заведена в середине', 'Заведена раньше всех'],
            array_column($page['feed']['projects'], 'value'),
        );
    }

    /**
     * Счётчик у обоих блоков один и считает ВСЁ портфолио, включая работу
     * в шапке. Лента на него опирается, чтобы отличить «работ нет» от
     * «все показаны шапкой», — поэтому расхождение здесь молча ломало бы
     * пустое состояние.
     */
    public function test_both_blocks_get_the_same_total_counting_the_hero_project(): void
    {
        $license = $this->createLicense([
            'domain' => 'total.example.com',
            'template_id' => 1,
        ]);

        $category = $this->createMebelCategory();
        foreach (range(1, 3) as $i) {
            $this->createProject($category, ['value' => "Работа {$i}", 'slug' => "rabota-{$i}"]);
        }

        $page = $this->renderProjectsPage($license, 'total.example.com');

        $this->assertSame(3, $page['hero']['total']);
        $this->assertSame(3, $page['feed']['total']);
        $this->assertCount(2, $page['feed']['projects']);
    }

    /**
     * Единственная работа целиком уходит в шапку, и лента остаётся пустой при
     * `total = 1`. Различить это от «работ нет вовсе» она обязана: во втором
     * случае показывается «Проектов пока нет», а в первом — ничего, иначе
     * плашка соврала бы поверх показанной работы.
     */
    public function test_single_project_fills_the_hero_and_leaves_the_feed_empty(): void
    {
        $license = $this->createLicense([
            'domain' => 'single.example.com',
            'template_id' => 1,
        ]);

        $this->createProject($this->createMebelCategory(), [
            'value' => 'Единственная работа',
            'slug' => 'edinstvennaya',
        ]);

        $page = $this->renderProjectsPage($license, 'single.example.com');

        $this->assertSame('Единственная работа', $page['hero']['latest']['value']);
        $this->assertSame([], $page['feed']['projects']);
        $this->assertSame(1, $page['feed']['total']);
    }

    public function test_favorites_is_an_editable_page_with_the_full_project_catalog(): void
    {
        $license = $this->createLicense([
            'domain' => 'favorites.example.com',
            'template_id' => 1,
        ]);
        $category = $this->createMebelCategory();
        $this->createProject($category, [
            'value' => 'Новая работа',
            'slug' => 'novaya',
            'created_at' => '2026-03-20 10:00:00',
        ]);
        $this->createProject($category, [
            'value' => 'Прежняя работа',
            'slug' => 'prezhnyaya',
            'created_at' => '2026-03-10 10:00:00',
        ]);
        $article = $this->createCatalogComponent(1, '/favorites', 1, 'FavoritesPage', 1);

        $result = ($this->resolver)(null, ['slug' => '/favorites'],
            $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());
        $block = collect($result['page']['componentsData'])->firstWhere('type', 'FavoritesPage');

        $this->assertSame('/favorites', $result['page']['slug']);
        $this->assertSame((string) $license->id, $result['page']['licenseId']);
        $this->assertNotNull($result['site']['ownerId']);
        $this->assertSame($article, $block['catalog']);
        $this->assertSame('Избранное', $block['data']['title']);
        $this->assertSame(['Новая работа', 'Прежняя работа'],
            array_column($block['data']['projects'], 'value'));
    }

    public function test_promo2_favorites_blocks_render_save_and_remain_isolated_by_license(): void
    {
        $license = $this->createLicense(['domain' => 'promo2-favorites.example.com', 'template_id' => 2]);
        $other = $this->createLicense(['domain' => 'other-favorites.example.com', 'template_id' => 2]);
        $heroCatalog = $this->createCatalogComponent(2, '/favorites', 16, 'FavoritesHero', 1);
        $galleryCatalog = $this->createCatalogComponent(2, '/favorites', 16, 'FavoritesGallery', 2);
        $render = fn (License $site) => ($this->resolver)(null, ['slug' => '/favorites'],
            $this->createContext(['X-Forwarded-Host' => $site->domain]), $this->createResolveInfo());

        $initial = $render($license);
        $blocks = collect($initial['page']['componentsData'])->keyBy('type');
        $this->assertSame(['FavoritesHero', 'FavoritesGallery'], $blocks->keys()->all());
        $this->assertSame('Избранное', $blocks['FavoritesHero']['data']['heading']);
        $this->assertSame($heroCatalog, $blocks['FavoritesHero']['catalog']);
        $this->assertSame($galleryCatalog, $blocks['FavoritesGallery']['catalog']);
        $this->assertArrayNotHasKey('items', $blocks['FavoritesGallery']['data']);

        $context = $this->createContext();
        $context->method('user')->willReturn($license->user);
        foreach (['FavoritesHero' => 'Мои идеи', 'FavoritesGallery' => 'Выбранная мебель'] as $type => $heading) {
            app(UpsertPageComponent::class)(null, [
                'page_id' => $initial['page']['id'], 'license_id' => $license->id,
                'type' => $type, 'data' => ['heading' => $heading],
            ], $context, $this->createResolveInfo());
        }
        $saved = collect($render($license)['page']['componentsData'])->keyBy('type');
        $this->assertSame('Мои идеи', $saved['FavoritesHero']['data']['heading']);
        $this->assertSame('Выбранная мебель', $saved['FavoritesGallery']['data']['heading']);
        $untouched = collect($render($other)['page']['componentsData'])->keyBy('type');
        $this->assertSame('Избранное', $untouched['FavoritesHero']['data']['heading']);
        $this->assertSame('Ваш выбор', $untouched['FavoritesGallery']['data']['heading']);
        $this->assertSame(0, PageComponent::where('license_id', $other->id)->count());
    }

    public function test_project_model_is_a_separate_editable_catalog_block_with_live_model_data(): void
    {
        $license = $this->createLicense(['domain' => 'model.example.com', 'template_id' => 1]);
        $category = $this->createMebelCategory();
        $model = ['url' => 'https://storage.yandexcloud.net/leget-main/mebel-models/test/model.glb'];
        $project = $this->createProject($category, ['value' => '26-100', 'slug' => 'project', 'meta' => ['model_3d' => $model]]);
        $article = $this->createCatalogComponent(1, '/mebel/{category}/{project}', 18, 'MebelProjectModel', 6);
        $result = ($this->resolver)(null, ['slug' => '/mebel/kitchens/project'],
            $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());
        $blocks = collect($result['page']['componentsData'])->keyBy('type');
        $this->assertArrayHasKey('MebelProjectHero', $blocks->all());
        $this->assertSame($article, $blocks['MebelProjectModel']['catalog']);
        $this->assertSame('Доступен просмотр 3D модели проекта', $blocks['MebelProjectModel']['data']['text']);
        $this->assertSame('Посмотреть в 3D', $blocks['MebelProjectModel']['data']['buttonText']);
        $this->assertSame($project->id, $blocks['MebelProjectModel']['data']['project']['id']);
        $this->assertSame($model, $blocks['MebelProjectModel']['data']['project']['meta']['model_3d']);
    }

    /** Портфолио пустое: шапке нечего показать, счётчик нулевой. */
    public function test_empty_portfolio_leaves_the_hero_without_a_project(): void
    {
        $license = $this->createLicense([
            'domain' => 'nothing.example.com',
            'template_id' => 1,
        ]);
        $this->createMebelCategory();

        $page = $this->renderProjectsPage($license, 'nothing.example.com');

        $this->assertNull($page['hero']['latest']);
        $this->assertSame(0, $page['hero']['total']);
        $this->assertSame(0, $page['feed']['total']);
    }

    /**
     * Проект без даты завершения из выдачи НЕ выпадает.
     *
     * Это регрессия, которая уже случилась: дата была условием показа, и у
     * тенанта с полным каталогом страница оказалась пустой — поле новое, и
     * заполнено оно ни у кого. Дата завершения — атрибут карточки, а не
     * пропуск в ленту.
     */
    public function test_projects_without_completion_date_are_kept(): void
    {
        $license = $this->createLicense([
            'domain' => 'nodate.example.com',
            'template_id' => 1,
        ]);

        $category = $this->createMebelCategory();

        $this->createProject($category, [
            'value' => 'Без даты завершения',
            'slug' => 'bez-daty',
            'completed_at' => null,
            'created_at' => '2026-03-20 10:00:00',
        ]);
        $this->createProject($category, [
            'value' => 'С датой завершения',
            'slug' => 's-datoy',
            'completed_at' => '2026-02-02',
            'created_at' => '2026-01-10 10:00:00',
        ]);

        $page = $this->renderProjectsPage($license, 'nodate.example.com');

        $this->assertSame('Без даты завершения', $page['hero']['latest']['value']);
        $this->assertNull($page['hero']['latest']['completedAt']);
        $this->assertSame('2026-02-02', $page['feed']['projects'][0]['completedAt']);
    }

    /**
     * Адрес публикуется усечённым: город и район, не дом и не квартира.
     *
     * Усечение делает выдача, а не форма. Тенант вводит полный адрес один раз
     * и не может случайно опубликовать больше, чем собирался, — а раз так,
     * поведение обязано быть закреплено тестом, иначе однажды «оптимизируют».
     * Проверяем и шапку, и ленту: усечение общее, но проходят они разными
     * ветками обогащения.
     */
    public function test_object_address_is_truncated_to_two_segments_everywhere(): void
    {
        $license = $this->createLicense([
            'domain' => 'address.example.com',
            'template_id' => 1,
        ]);

        $category = $this->createMebelCategory();

        $this->createProject($category, [
            'value' => 'Полный адрес',
            'slug' => 'polnyy-adres',
            'created_at' => '2026-03-03 10:00:00',
            'object_address' => 'Москва, Хамовники, ул. Примерная, 1, кв. 42',
        ]);
        $this->createProject($category, [
            'value' => 'Только город',
            'slug' => 'tolko-gorod',
            'created_at' => '2026-03-02 10:00:00',
            'object_address' => 'Москва',
        ]);
        $this->createProject($category, [
            'value' => 'Адреса нет',
            'slug' => 'adresa-net',
            'created_at' => '2026-03-01 10:00:00',
            'object_address' => null,
        ]);

        $page = $this->renderProjectsPage($license, 'address.example.com');

        $this->assertSame('Москва, Хамовники', $page['hero']['latest']['objectAddress']);
        $this->assertSame('Москва', $page['feed']['projects'][0]['objectAddress']);
        $this->assertNull($page['feed']['projects'][1]['objectAddress']);
    }

    /**
     * Работы отключённой рубрики в выдачу не попадают.
     *
     * Карточка ведёт на `/mebel/{category}/{project}`, а отключённую категорию
     * RenderPage не резолвит — то есть страница вела бы на 404 из собственного
     * списка.
     */
    public function test_disabled_categories_are_skipped(): void
    {
        $license = $this->createLicense([
            'domain' => 'disabled.example.com',
            'template_id' => 1,
        ]);

        $visible = $this->createMebelCategory();
        $hidden = $this->createMebelCategory([
            'value' => 'Гардеробные',
            'slug' => 'wardrobes',
            'is_enabled' => false,
        ]);

        $this->createProject($visible, ['value' => 'Видимый проект', 'slug' => 'vidimyy-proekt']);
        $this->createProject($hidden, [
            'value' => 'Проект скрытой рубрики',
            'slug' => 'proekt-skrytoy-rubriki',
        ]);

        $page = $this->renderProjectsPage($license, 'disabled.example.com');

        $this->assertSame('Видимый проект', $page['hero']['latest']['value']);
        $this->assertSame(1, $page['hero']['total']);
    }

    /** Паспорт из `meta` доезжает до выдачи списками, а не строкой. */
    public function test_maker_and_brands_come_from_meta(): void
    {
        $license = $this->createLicense([
            'domain' => 'meta.example.com',
            'template_id' => 1,
        ]);

        $this->createProject($this->createMebelCategory(), [
            'value' => 'Кухня с паспортом',
            'slug' => 'kuhnya-s-pasportom',
            'completed_at' => '2026-03-14',
            'meta' => [
                'maker' => 'Собственное производство',
                'hardware_brands' => ['Blum', 'Hettich'],
                'appliance_brands' => ['Bosch'],
            ],
        ]);

        $latest = $this->renderProjectsPage($license, 'meta.example.com')['hero']['latest'];

        $this->assertSame('Собственное производство', $latest['maker']);
        $this->assertSame(['Blum', 'Hettich'], $latest['hardwareBrands']);
        $this->assertSame(['Bosch'], $latest['applianceBrands']);
    }

    /** Проект без паспорта отдаётся пустыми списками, а не null. */
    public function test_missing_meta_becomes_empty_lists(): void
    {
        $license = $this->createLicense([
            'domain' => 'nometa.example.com',
            'template_id' => 1,
        ]);

        $this->createProject($this->createMebelCategory(), [
            'value' => 'Без паспорта',
            'slug' => 'bez-pasporta',
        ]);

        $latest = $this->renderProjectsPage($license, 'nometa.example.com')['hero']['latest'];

        $this->assertNull($latest['maker']);
        $this->assertSame([], $latest['hardwareBrands']);
        $this->assertSame([], $latest['applianceBrands']);
    }

    /**
     * Страница `/projects` целиком: шапка с последней работой и лента с
     * остальными. Возвращаем оба блока — граница между ними и есть то, что
     * эти тесты проверяют.
     *
     * @return array{hero: array<string, mixed>, feed: array<string, mixed>}
     */
    private function renderProjectsPage(License $license, string $domain): array
    {
        $result = ($this->resolver)(
            null,
            ['slug' => '/projects'],
            $this->createContext(['X-Forwarded-Host' => $domain]),
            $this->createResolveInfo()
        );

        $components = collect($result['page']['componentsData']);
        $hero = $components->firstWhere('type', 'ProjectsHero');
        $feed = $components->firstWhere('type', 'ProjectsFeed');

        $this->assertNotNull($hero, 'Блок ProjectsHero не отрендерился на /projects');
        $this->assertNotNull($feed, 'Блок ProjectsFeed не отрендерился на /projects');

        return ['hero' => $hero['data'], 'feed' => $feed['data']];
    }

    public function test_countertop_directory_and_dynamic_brand_follow_material_visibility(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'value' => 'Столешницы', 'slug' => 'stoleshnica']);
        $material = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'value' => 'Кварцевый агломерат', 'slug' => 'kvarc', 'is_enabled' => true]);
        $brand = CatalogBrand::create([
            'category_id' => $material->id,
            'value' => 'Тестовый бренд',
            'slug' => 'test-brand',
            'description' => 'Короткое описание бренда',
            'full_description' => '<!--leget-rich-text:v1--><p>Полное описание бренда</p>',
        ]);
        $otherBrand = CatalogBrand::create(['category_id' => $material->id, 'value' => 'Другой бренд', 'slug' => 'other-brand']);
        CatalogBrand::create(['category_id' => $material->id, 'value' => 'Неактивный', 'slug' => 'inactive', 'is_active' => false]);
        $context = $this->createContext(['X-Forwarded-Host' => $license->domain]);
        $render = fn ($slug) => ($this->resolver)(null, ['slug' => $slug], $context, $this->createResolveInfo());
        $components = collect($render('/stoleshnica')['page']['componentsData']);
        $materials = $components->firstWhere('type', 'StoleshnicaSidebar')['data']['categories'];
        $cards = $components->firstWhere('type', 'StoleshnicaBrands')['data']['brands'];
        $this->assertSame($materials[0]['brands'], $cards);
        $this->assertCount(2, $cards);
        $this->assertContains('/stoleshnica/kvarc/test-brand', array_column($cards, 'href'));
        $dynamic = $render('/stoleshnica/kvarc/test-brand');
        $this->assertSame('/stoleshnica/{material}/{brand}', $dynamic['page']['seo']['pattern']);
        $brandComponents = collect($dynamic['page']['componentsData']);
        $this->assertSame(
            ['StoleshnicaSidebar', 'StoleshnicaBrandHero', 'BrandAbout', 'StoleshnicaBrands', 'StoleshnicaServices'],
            $brandComponents->pluck('type')->take(5)->all(),
        );
        $hero = $brandComponents->firstWhere('type', 'StoleshnicaBrandHero')['data'];
        $this->assertSame($brand->value, $hero['title']);
        $this->assertSame($brand->description, $hero['description']);
        $this->assertSame($brand->full_description, $brandComponents->firstWhere('type', 'BrandAbout')['data']['description']);
        $this->assertTrue($brandComponents->firstWhere('type', 'BrandAbout')['data']['managedBrand']);
        $this->assertSame([$otherBrand->id], array_column($brandComponents->firstWhere('type', 'StoleshnicaBrands')['data']['brands'], 'id'));
        $otherBrandComponents = collect($render('/stoleshnica/kvarc/other-brand')['page']['componentsData']);
        $this->assertSame([$brand->id], array_column($otherBrandComponents->firstWhere('type', 'StoleshnicaBrands')['data']['brands'], 'id'));
        $sidebar = collect($dynamic['page']['componentsData'])->firstWhere('type', 'StoleshnicaSidebar')['data'];
        $this->assertSame('kvarc', $sidebar['activeSlug']);
        $this->assertSame('test-brand', $sidebar['activeBrandSlug']);
        $this->assertSame('/stoleshnica/{material}', $render('/stoleshnica/kvarc')['page']['seo']['pattern']);

        $page = Page::create(['license_id' => $license->id, 'slug' => '/stoleshnica/kvarc/test-brand']);
        PageComponent::create([
            'license_id' => $license->id, 'page_id' => $page->id, 'type' => 'StoleshnicaBrandHero',
            'data' => ['title' => 'Свой заголовок', 'description' => ''], 'is_active' => true,
        ]);
        Cache::flush();
        $savedHero = collect($render('/stoleshnica/kvarc/test-brand')['page']['componentsData'])->firstWhere('type', 'StoleshnicaBrandHero')['data'];
        $this->assertSame('Свой заголовок', $savedHero['title']);
        $this->assertSame('', $savedHero['description']);

        $license->catalog_settings = ['categories' => [$material->id => false]];
        $license->save();
        $cards = collect($render('/stoleshnica')['page']['componentsData'])->firstWhere('type', 'StoleshnicaBrands')['data']['brands'];
        $this->assertFalse($cards[0]['is_enabled']);
        $this->expectException(GraphQLException::class);
        $render('/stoleshnica/kvarc/test-brand');
    }

    public function test_countertop_brand_cannot_open_under_wrong_material_or_when_inactive(): void
    {
        $license = $this->createLicense(['template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'value' => 'Столешницы', 'slug' => 'stoleshnica']);
        $quartz = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'value' => 'Кварц', 'slug' => 'kvarc', 'is_enabled' => true]);
        Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id, 'value' => 'Акрил', 'slug' => 'akril', 'is_enabled' => true]);
        CatalogBrand::create(['category_id' => $quartz->id, 'value' => 'Brand', 'slug' => 'brand']);
        CatalogBrand::create(['category_id' => $quartz->id, 'value' => 'Inactive', 'slug' => 'inactive', 'is_active' => false]);
        foreach (['/stoleshnica/akril/brand', '/stoleshnica/kvarc/missing', '/stoleshnica/kvarc/inactive', '/stoleshnica/kvarc/brand/extra'] as $slug) {
            // Even a saved concrete page must not bypass catalog validation.
            Page::create(['license_id' => $license->id, 'slug' => $slug]);
            try {
                ($this->resolver)(null, ['slug' => $slug], $this->createContext(['X-Forwarded-Host' => $license->domain]), $this->createResolveInfo());
                $this->fail('Invalid brand URL must fail: '.$slug);
            } catch (GraphQLException $exception) {
                $this->assertSame('Page not found', $exception->getMessage());
            }
        }
    }

    public function test_furnitura_shops_have_cards_and_separate_description_pages(): void
    {
        $license = $this->createLicense(['domain' => 'furnitura.example.com', 'template_id' => 1]);
        $rubric = Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Фурнитура',
            'slug' => 'furnitura',
        ]);
        $entries = (require base_path('../leget-db/config/catalog.php'))['furnitura'];
        foreach ($entries as $entry) {
            Category::create(array_merge($entry, [
                'key' => (string) Str::ulid(),
                'rubric_id' => $rubric->id,
            ]));
        }

        $render = fn (string $slug) => ($this->resolver)(
            null,
            ['slug' => $slug],
            $this->createContext(['X-Forwarded-Host' => $license->domain]),
            $this->createResolveInfo()
        );

        $listing = collect($render('/furnitura')['page']['componentsData']);
        $cards = $listing->firstWhere('type', 'FurnituraShops')['data']['shops'];
        $this->assertSame(['mdm', 'makmart', 'duslar'], array_column($cards, 'slug'));
        $this->assertSame($cards, $listing->firstWhere('type', 'FurnituraSidebar')['data']['shops']);

        foreach ($entries as $entry) {
            $page = $render('/furnitura/'.$entry['slug']);
            $components = collect($page['page']['componentsData']);
            $this->assertSame(
                ['FurnituraSidebar', 'FurnituraShopHero', 'BrandAbout', 'FurnituraCTA'],
                $components->pluck('type')->take(4)->all()
            );
            $this->assertSame($entry['value'], $components->firstWhere('type', 'FurnituraShopHero')['data']['title']);
            $this->assertSame($entry['full_description'], $components->firstWhere('type', 'BrandAbout')['data']['description']);
            $this->assertSame($entry['seo_title'], $page['page']['seo']['title']);
        }

        $paths = app(PublicSitePages::class)->paths($license);
        $this->assertContains('/furnitura/makmart', $paths);
        $documents = app(SiteSearch::class)->documents($license);
        $makmart = collect($documents)->firstWhere('url', '/furnitura/makmart');
        $this->assertStringContainsString('Макмарт', $makmart['text']);

        $license->catalog_settings = ['categories' => [Category::where('slug', 'mdm')->value('id') => false]];
        $license->save();
        $this->expectException(GraphQLException::class);
        $render('/furnitura/mdm');
    }

    /** Бренд бытовой техники — категория рубрики «bytovaya-tehnika». */
    /**
     * Страница бренда сантехники собирается так же, как страница бренда
     * бытовой техники: состав блоков — из конфига, заголовок и описание
     * шапки — из строки справочника рубрики «santehnika».
     */
    public function test_santehnika_brand_slug_resolves_to_the_brand_page_template(): void
    {
        $license = $this->createLicense([
            'domain' => 'santehnika-brand.example.com',
            'template_id' => 1,
        ]);

        $this->createSantehnikaBrand([
            'value' => 'Omoikiri',
            'slug' => 'omoikiri',
            'description' => 'Кухонные мойки и смесители Omoikiri: гранитные и стальные модели.',
            'full_description' => '<!--leget-rich-text:v1--><p>Полное описание Omoikiri</p>',
            'logo' => 'https://storage.yandexcloud.net/leget-main/templates/promo-1/omoikiri-logo.svg',
            'seo_title' => 'Сантехника Omoikiri — каталог',
            'seo_description' => 'Мойки и смесители Omoikiri для кухни.',
            'seo_keywords' => 'Omoikiri, мойка Omoikiri',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'santehnika-brand.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/santehnika/omoikiri'],
            $context,
            $this->createResolveInfo()
        );

        // Глобальные блоки (футер) дописываются после блоков страницы — сверяем
        // только состав самой страницы.
        $types = collect($result['page']['componentsData'])->pluck('type')->take(5)->all();
        $this->assertSame(
            ['SantehnikaSidebar', 'SantehnikaBrandHero', 'BrandAbout', 'SantehnikaBenefits', 'SantehnikaCTA'],
            $types
        );

        $components = collect($result['page']['componentsData']);
        $hero = $components->firstWhere('type', 'SantehnikaBrandHero');
        $this->assertSame('Omoikiri', $hero['data']['title']);
        $this->assertSame(
            'Кухонные мойки и смесители Omoikiri: гранитные и стальные модели.',
            $hero['data']['description']
        );
        $this->assertSame(
            'https://storage.yandexcloud.net/leget-main/templates/promo-1/omoikiri-logo.svg',
            $hero['data']['logo'],
        );
        $this->assertSame(
            '<!--leget-rich-text:v1--><p>Полное описание Omoikiri</p>',
            $components->firstWhere('type', 'BrandAbout')['data']['description'],
        );
        $this->assertSame('omoikiri', $hero['data']['brandSlug']);
        $this->assertSame('Сантехника Omoikiri — каталог', $result['page']['seo']['title']);
        $this->assertSame('Мойки и смесители Omoikiri для кухни.', $result['page']['seo']['description']);
        $this->assertSame('Omoikiri, мойка Omoikiri', $result['page']['seo']['keywords']);

        // Сайдбар подсвечивает открытый бренд.
        $sidebar = collect($result['page']['componentsData'])->firstWhere('type', 'SantehnikaSidebar');
        $this->assertSame('omoikiri', $sidebar['data']['activeSlug']);
    }

    /**
     * Отключённый бренд не должен открываться по прямому адресу: тумблер
     * сайдбара обязан закрывать и саму страницу.
     */
    public function test_disabled_santehnika_brand_page_is_not_found(): void
    {
        $license = $this->createLicense([
            'domain' => 'santehnika-off.example.com',
            'template_id' => 1,
        ]);

        $this->createSantehnikaBrand(['value' => 'EMAR', 'slug' => 'emar', 'is_enabled' => false]);

        $this->expectException(GraphQLException::class);

        ($this->resolver)(
            null,
            ['slug' => '/santehnika/emar'],
            $this->createContext(['X-Forwarded-Host' => 'santehnika-off.example.com']),
            $this->createResolveInfo()
        );
    }

    /**
     * Slug уникален на все рубрики сразу, поэтому маршрут бренда сантехники
     * обязан проверять рубрику — иначе бренд техники открылся бы по адресу
     * сантехники.
     */
    public function test_santehnika_brand_route_ignores_categories_of_other_rubrics(): void
    {
        $license = $this->createLicense([
            'domain' => 'santehnika-foreign.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand(['value' => 'Bosch', 'slug' => 'bosch']);

        $this->expectException(GraphQLException::class);

        ($this->resolver)(
            null,
            ['slug' => '/santehnika/bosch'],
            $this->createContext(['X-Forwarded-Host' => 'santehnika-foreign.example.com']),
            $this->createResolveInfo()
        );
    }

    /** Карточки брендов на /santehnika берут список из справочника, как сайдбар. */
    public function test_santehnika_brand_cards_come_from_the_directory(): void
    {
        $license = $this->createLicense([
            'domain' => 'santehnika-cards.example.com',
            'template_id' => 1,
        ]);

        $this->createSantehnikaBrand(['value' => 'Omoikiri', 'slug' => 'omoikiri', 'sort_order' => 10]);
        $this->createSantehnikaBrand(['value' => 'Pereal', 'slug' => 'pereal', 'sort_order' => 20]);

        $result = ($this->resolver)(
            null,
            ['slug' => '/santehnika'],
            $this->createContext(['X-Forwarded-Host' => 'santehnika-cards.example.com']),
            $this->createResolveInfo()
        );

        $cards = collect($result['page']['componentsData'])->firstWhere('type', 'SantehnikaBrands');
        $this->assertSame(
            ['Omoikiri', 'Pereal'],
            collect($cards['data']['brands'])->pluck('value')->all()
        );
    }

    public function test_inactive_appliance_brands_are_absent_from_sidebar_and_cards(): void
    {
        $license = $this->createLicense([
            'domain' => 'appliance-active-only.example.com',
            'template_id' => 1,
        ]);

        $this->createBrand(['value' => 'Bosch', 'slug' => 'bosch', 'sort_order' => 10]);
        $this->createBrand([
            'value' => 'Siemens',
            'slug' => 'siemens',
            'sort_order' => 20,
            'is_active' => false,
        ]);

        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika'],
            $this->createContext(['X-Forwarded-Host' => 'appliance-active-only.example.com']),
            $this->createResolveInfo()
        );

        $components = collect($result['page']['componentsData'])->keyBy('type');
        foreach (['ByttehnikaSidebar', 'ByttehnikaBrands'] as $type) {
            $this->assertSame(
                ['Bosch'],
                collect($components[$type]['data']['brands'])->pluck('value')->all(),
            );
        }
    }

    private function createSantehnikaBrand(array $attributes = []): Category
    {
        $rubric = Rubric::where('slug', 'santehnika')->first() ?? Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Сантехника',
            'slug' => 'santehnika',
        ]);

        return Category::create(array_merge([
            'key' => (string) Str::ulid(),
            'rubric_id' => $rubric->id,
            'value' => 'Omoikiri',
            'slug' => 'omoikiri',
            'is_active' => true,
            'is_enabled' => true,
        ], $attributes));
    }

    private function createBrand(array $attributes = []): Category
    {
        $rubric = Rubric::where('slug', 'bytovaya-tehnika')->first() ?? Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Бытовая техника',
            'slug' => 'bytovaya-tehnika',
        ]);

        return Category::create(array_merge([
            'key' => (string) Str::ulid(),
            'rubric_id' => $rubric->id,
            'value' => 'Bosch',
            'slug' => 'bosch',
            'is_active' => true,
            'is_enabled' => true,
        ], $attributes));
    }

    private function createMebelCategory(array $attributes = []): Category
    {
        $rubric = Rubric::where('slug', 'mebel')->first() ?? Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Мебель',
            'slug' => 'mebel',
        ]);

        return Category::create(array_merge([
            'key' => (string) Str::ulid(),
            'rubric_id' => $rubric->id,
            'value' => 'Кухни',
            'slug' => 'kitchens',
            'is_active' => true,
            'is_enabled' => true,
        ], $attributes));
    }

    /**
     * `created_at` задаётся в обход массового присвоения: его нет в `$fillable`,
     * и через `create()` он молча заменяется текущим временем — все проекты
     * оказываются созданными в одну секунду, порядок держится только на ULID,
     * и тест сортировки проверяет не то, что написано.
     */
    private function createProject(Category $category, array $attributes = []): MebelProject
    {
        $createdAt = $attributes['created_at'] ?? null;
        unset($attributes['created_at']);

        $project = MebelProject::create(array_merge([
            'key' => (string) Str::ulid(),
            'category_id' => $category->id,
            'is_active' => true,
        ], $attributes));

        if ($createdAt !== null) {
            $project->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $project;
    }

    public function test_static_page_returns_page_seo_metadata(): void
    {
        $license = $this->createLicense([
            'domain' => 'seo.example.com',
            'name' => 'Мебельная студия',
            'meta_description' => 'Описание сайта по умолчанию',
        ]);

        Page::create([
            'license_id' => $license->id,
            'slug' => '/about',
            'seo_title' => 'О студии — мебель на заказ',
            'seo_description' => 'Проектируем и производим мебель по индивидуальным размерам.',
            'seo_keywords' => 'мебель на заказ, дизайн мебели',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'seo.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/about'],
            $context,
            $this->createResolveInfo()
        );

        $this->assertSame('О студии — мебель на заказ', $result['page']['seo']['title']);
        $this->assertSame(
            'Проектируем и производим мебель по индивидуальным размерам.',
            $result['page']['seo']['description']
        );
        $this->assertSame('мебель на заказ, дизайн мебели', $result['page']['seo']['keywords']);
        $this->assertFalse($result['page']['seo']['isDynamic']);
        $this->assertSame('/about', $result['page']['requestedSlug']);
    }

    public function test_dynamic_page_renders_configurable_seo_template(): void
    {
        $license = $this->createLicense([
            'domain' => 'dynamic-seo.example.com',
            'name' => 'Ателье кухни',
            'template_id' => 1,
        ]);

        Page::create([
            'license_id' => $license->id,
            'slug' => '/mebel/{category}',
            'seo_title' => '{category} на заказ — {site}',
            'seo_description' => '{category_description}. Рассчитайте стоимость в {site}.',
            'seo_keywords' => 'мебель на заказ, кухни',
        ]);

        $rubric = Rubric::create([
            'key' => (string) Str::ulid(),
            'value' => 'Мебель',
            'slug' => 'mebel',
        ]);

        Category::create([
            'key' => (string) Str::ulid(),
            'rubric_id' => $rubric->id,
            'value' => 'Кухни',
            'slug' => 'kuhni',
            'description' => 'Кухни по индивидуальным размерам',
            'is_active' => true,
            'is_enabled' => true,
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'dynamic-seo.example.com']);
        $result = ($this->resolver)(
            null,
            ['slug' => '/mebel/kuhni'],
            $context,
            $this->createResolveInfo()
        );

        $seo = $result['page']['seo'];

        $this->assertSame('Кухни на заказ — Ателье кухни', $seo['title']);
        $this->assertSame(
            'Кухни по индивидуальным размерам. Рассчитайте стоимость в Ателье кухни.',
            $seo['description']
        );
        $this->assertSame('{category} на заказ — {site}', $seo['rawTitle']);
        $this->assertTrue($seo['isDynamic']);
        $this->assertSame('/mebel/{category}', $seo['pattern']);
        $this->assertSame('/mebel/kuhni', $result['page']['requestedSlug']);
        $this->assertContains(
            ['token' => '{category}', 'label' => 'Название категории', 'value' => 'Кухни'],
            $seo['variables']
        );
    }

    public function test_dynamic_shared_brand_uses_directory_seo_without_saved_page(): void
    {
        $license = $this->createLicense([
            'domain' => 'brand-seo.example.com',
            'name' => 'Общее название сайта',
            'meta_description' => 'Общее описание сайта',
            'template_id' => 1,
        ]);
        $this->createBrand([
            'value' => 'SMEG',
            'slug' => 'smeg',
            'description' => 'Краткое описание SMEG',
            'seo_title' => 'Техника SMEG — каталог',
            'seo_description' => 'Итальянская бытовая техника SMEG для кухни.',
            'seo_keywords' => 'SMEG, техника SMEG',
        ]);

        $result = ($this->resolver)(
            null,
            ['slug' => '/bytovaya-tehnika/smeg'],
            $this->createContext(['X-Forwarded-Host' => 'brand-seo.example.com']),
            $this->createResolveInfo()
        );

        $seo = $result['page']['seo'];
        $this->assertSame('Техника SMEG — каталог', $seo['title']);
        $this->assertSame('Итальянская бытовая техника SMEG для кухни.', $seo['description']);
        $this->assertSame('SMEG, техника SMEG', $seo['keywords']);
        $this->assertNull($seo['rawTitle']);
        $this->assertNull($seo['rawDescription']);
        $this->assertTrue($seo['isDynamic']);
        $this->assertSame('/bytovaya-tehnika/{brand}', $seo['pattern']);
        $this->assertSame('/bytovaya-tehnika/smeg', $result['page']['requestedSlug']);
    }

    public function test_caches_response_in_redis(): void
    {
        $license = $this->createLicense(['domain' => 'cached.example.com']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/',
        ]);

        $context = $this->createContext(['X-Forwarded-Host' => 'cached.example.com']);

        // First call — cache miss, should store
        $result1 = ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());

        // Verify cache was populated
        $cached = Cache::tags(["license:{$license->id}"])->get($this->renderCacheKey($license->id, '/'));
        $this->assertNotNull($cached);
        $this->assertSame($result1, $cached);
    }

    public function test_returns_cached_response_on_cache_hit(): void
    {
        $license = $this->createLicense(['domain' => 'hit.example.com']);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/',
        ]);

        $cachedResponse = [
            'site' => ['name' => 'Cached Site', 'metaDescription' => 'Cached'],
            'page' => ['slug' => '/', 'componentsData' => [['type' => 'Hero', 'data' => ['title' => 'Cached']]]],
        ];

        Cache::tags(["license:{$license->id}"])->put($this->renderCacheKey($license->id, '/'), $cachedResponse, 3600);

        $context = $this->createContext(['X-Forwarded-Host' => 'hit.example.com']);
        $result = ($this->resolver)(null, ['slug' => '/'], $context, $this->createResolveInfo());

        // Should return cached data, not DB data
        $this->assertSame('Cached Site', $result['site']['name']);
    }

    public function test_ignores_legacy_cache_after_response_contract_change(): void
    {
        $license = $this->createLicense([
            'domain' => 'legacy-cache.example.com',
            'name' => 'Current Site',
        ]);
        Page::create([
            'license_id' => $license->id,
            'slug' => '/mebel',
        ]);

        Cache::tags(["license:{$license->id}"])->put("render:{$license->id}:/mebel", [
            'site' => ['name' => 'Stale Site'],
            'page' => ['slug' => '/mebel', 'componentsData' => []],
        ], 3600);

        $context = $this->createContext(['X-Forwarded-Host' => 'legacy-cache.example.com']);
        $result = ($this->resolver)(null, ['slug' => '/mebel'], $context, $this->createResolveInfo());

        $this->assertSame('Current Site', $result['site']['name']);
        $this->assertSame('/mebel', $result['page']['requestedSlug']);
        $this->assertArrayHasKey('seo', $result['page']);
    }

    public function test_site_search_uses_merged_content_and_isolates_tenants(): void
    {
        config(['templates' => [1 => ['pages' => [
            '/' => [['type' => 'HeroMain', 'defaults' => ['title' => 'Кухня мечты']]],
            '/about' => [['type' => 'AboutHero', 'defaults' => ['description' => 'Уникальный дефолт']]],
            '/404' => [['type' => 'NotFound', 'defaults' => ['title' => 'Кухня ошибка']]],
        ]]]]);
        $license = $this->createLicense(['template_id' => 1]);
        $other = $this->createLicense(['template_id' => 1, 'domain' => 'other.example.com']);
        $page = Page::create(['license_id' => $license->id, 'slug' => '/about']);
        PageComponent::create(['license_id' => $license->id, 'page_id' => $page->id,
            'type' => 'AboutHero', 'data' => ['title' => 'Кухня на заказ', 'description' => '<p>Редкий фасад</p>'], 'is_active' => true]);
        $context = $this->createContext(['X-Forwarded-Host' => 'example.com']);
        $search = app(SearchSite::class);
        $result = $search(null, ['query' => 'КУХ'], $context, $this->createResolveInfo());
        $this->assertSame(2, $result['total']);
        $this->assertSame(['/', '/about'], array_column($result['items'], 'url'));
        $this->assertSame(0, $search(null, ['query' => 'дефолт'], $context, $this->createResolveInfo())['total']);
        $this->assertSame(1, $search(null, ['query' => 'Редкий'], $context, $this->createResolveInfo())['total']);
        $otherContext = $this->createContext(['X-Forwarded-Host' => $other->domain]);
        $this->assertSame(0, $search(null, ['query' => 'Редкий'], $otherContext, $this->createResolveInfo())['total']);
        $this->assertSame(0, $search(null, ['query' => 'ку'], $context, $this->createResolveInfo())['total']);
    }

    public function test_b2b_uses_the_same_published_companies_across_promo1_sites(): void
    {
        $first = $this->createLicense(['template_id' => 1]);
        $second = $this->createLicense(['template_id' => 1, 'domain' => 'second.example.com']);
        $otherTemplate = $this->createLicense(['template_id' => 2, 'domain' => 'other.example.com']);
        $company = $this->directoryProfile('manufacturer', 'Альфа Фасады');
        $logo = 'https://storage.yandexcloud.net/leget-main/partner-logos/example/logo.webp';
        $company->forceFill(['directory_card' => $company->directory_card + ['logoUrl' => $logo, 'logoKey' => 'private-key']])->save();
        $path = '/b2b/'.$company->id;
        $this->directoryProfile('supplier', 'Бета Комплект');
        $this->directoryProfile('manufacturer', 'Скрытая компания', published: false);
        $this->directoryProfile('supplier', 'Отозванный участник', role: Role::Client);
        $this->directoryProfile('designer', 'Дизайнер');
        $this->directoryProfile('manufacturer', 'Заявка на рассмотрении', status: 'pending');
        $viewer = $this->b2bViewer(Role::Partner);
        $this->actingAs($viewer, 'api');

        $list = 'query($type: PartnerCompanyType) {
            partnerCompanies(type: $type) { items { path name description city logoUrl } page lastPage }
        }';
        $detail = 'query($slug: String!) { renderPage(slug: $slug) { page { seo { title } componentsData } } }';
        foreach ([$first, $second] as $site) {
            $headers = ['X-Forwarded-Host' => $site->domain];
            $result = $this->postJson('/graphql', ['query' => $list], $headers)->assertOk();
            $this->assertNull($result->json('errors'), $result->getContent());
            $result->assertJsonCount(2, 'data.partnerCompanies.items')
                ->assertJsonPath('data.partnerCompanies.items.0.path', $path)
                ->assertJsonPath('data.partnerCompanies.items.0.logoUrl', $logo)
                ->assertJsonPath('data.partnerCompanies.items.1.logoUrl', null);
            $this->postJson('/graphql', ['query' => $list, 'variables' => ['type' => 'MANUFACTURER']], $headers)
                ->assertJsonCount(1, 'data.partnerCompanies.items')
                ->assertJsonPath('data.partnerCompanies.items.0.name', 'Альфа Фасады');
            $this->postJson('/graphql', ['query' => $detail, 'variables' => ['slug' => $path]], $headers)->assertOk()
                ->assertJsonPath('data.renderPage.page.seo.title', 'Альфа Фасады — Каталог B2B')
                ->assertJsonPath('data.renderPage.page.componentsData.0.data.company.email', 'sales@example.com')
                ->assertJsonPath('data.renderPage.page.componentsData.0.data.company.logoUrl', $logo)
                ->assertJsonMissingPath('data.renderPage.page.componentsData.0.data.company.logoKey')
                ->assertJsonMissingPath('data.renderPage.page.componentsData.0.data.company.inn')
                ->assertJsonMissingPath('data.renderPage.page.componentsData.0.data.company.comment');
            // Каталог закрыт ролями: в sitemap его адресов нет даже при открытом доступе.
            $this->assertNotContains($path, app(PublicSitePages::class)->paths($site));
            $this->assertNotContains('/b2b', app(PublicSitePages::class)->paths($site));
        }

        $otherHeaders = ['X-Forwarded-Host' => $otherTemplate->domain];
        $this->postJson('/graphql', ['query' => $list], $otherHeaders)
            ->assertJsonPath('errors.0.extensions.code', 'PAGE_NOT_FOUND');
        $this->postJson('/graphql', ['query' => $detail, 'variables' => ['slug' => $path]], $otherHeaders)
            ->assertJsonPath('errors.0.extensions.code', 'PAGE_NOT_FOUND');
        $this->assertNotContains($path, app(PublicSitePages::class)->paths($otherTemplate));

        $search = app(SearchSite::class);
        $context = $this->createContext(['X-Forwarded-Host' => $first->domain], $viewer);
        $info = $this->createResolveInfo();
        $this->assertSame($path, $search(null, ['query' => 'Альфа'], $context, $info)['items'][0]['url']);
        $company->forceFill(['directory_published_at' => null])->save();
        $this->assertSame(0, $search(null, ['query' => 'Альфа'], $context, $info)['total']);
        $this->assertNotContains($path, app(PublicSitePages::class)->paths($first));
        $this->postJson('/graphql', ['query' => $detail, 'variables' => ['slug' => $path]],
            ['X-Forwarded-Host' => $first->domain])->assertJsonPath('errors.0.extensions.code', 'PAGE_NOT_FOUND');
    }

    public function test_b2b_catalog_is_open_only_to_staff_partners_and_curators(): void
    {
        $site = $this->createLicense(['template_id' => 1]);
        $company = $this->directoryProfile('manufacturer', 'Альфа Фасады');
        $path = '/b2b/'.$company->id;
        $headers = ['X-Forwarded-Host' => $site->domain];
        $list = '{ partnerCompanies { items { name } } }';
        $detail = 'query($slug: String!) { renderPage(slug: $slug) { page { componentsData } } }';
        $search = app(SearchSite::class);
        $info = $this->createResolveInfo();

        $denied = function (?User $user) use ($headers, $list, $detail, $path, $search, $info): void {
            $label = $user?->role->value ?? 'guest';
            $this->postJson('/graphql', ['query' => $list], $headers)
                ->assertJsonPath('errors.0.extensions.code', 'B2B_ACCESS_DENIED')
                ->assertJsonMissingPath('data.partnerCompanies.items');
            // Отказ одинаков для существующей и выдуманной компании — перебором
            // гость не узнает, кто есть в каталоге.
            foreach (['/b2b', $path, '/b2b/01arz3ndektsv4rrffq69g5fav'] as $slug) {
                $this->postJson('/graphql', ['query' => $detail, 'variables' => ['slug' => $slug]], $headers)
                    ->assertJsonPath('errors.0.extensions.code', 'B2B_ACCESS_DENIED');
            }
            $context = $this->createContext($headers, $user);
            $this->assertSame(0, $search(null, ['query' => 'Альфа'], $context, $info)['total'], $label);
        };

        $denied(null);
        foreach ([Role::Client, Role::Student] as $role) {
            $user = $this->b2bViewer($role);
            $this->actingAs($user, 'api');
            $denied($user);
        }

        foreach ([Role::Superadmin, Role::Admin, Role::Manager, Role::Partner, Role::Curator] as $role) {
            $user = $this->b2bViewer($role);
            $this->actingAs($user, 'api');
            $this->postJson('/graphql', ['query' => $list], $headers)
                ->assertJsonMissingPath('errors')
                ->assertJsonPath('data.partnerCompanies.items.0.name', 'Альфа Фасады');
            foreach (['/b2b', $path] as $slug) {
                $this->postJson('/graphql', ['query' => $detail, 'variables' => ['slug' => $slug]], $headers)
                    ->assertJsonMissingPath('errors');
            }
            $context = $this->createContext($headers, $user);
            $this->assertSame($path, $search(null, ['query' => 'Альфа'], $context, $info)['items'][0]['url'], $role->value);
        }
    }

    public function test_b2b_directory_paginates_after_applying_the_filter(): void
    {
        $site = $this->createLicense(['template_id' => 1]);
        $this->actingAs($this->b2bViewer(Role::Manager), 'api');
        for ($number = 1; $number <= 25; $number++) {
            $this->directoryProfile('supplier', sprintf('Поставщик %02d', $number));
        }
        $this->directoryProfile('manufacturer', 'Фабрика');

        $result = $this->postJson('/graphql', ['query' => '{
            partnerCompanies(type: SUPPLIER, page: 2) { items { name } page lastPage }
        }'], ['X-Forwarded-Host' => $site->domain])->assertOk();
        $this->assertNull($result->json('errors'), $result->getContent());
        $result->assertJsonPath('data.partnerCompanies.page', 2)
            ->assertJsonPath('data.partnerCompanies.lastPage', 2)
            ->assertJsonCount(1, 'data.partnerCompanies.items')
            ->assertJsonPath('data.partnerCompanies.items.0.name', 'Поставщик 25');

        $this->postJson('/graphql', ['query' => '{
            partnerCompanies(type: SUPPLIER, page: 2, perPage: 9) { items { name } page lastPage }
        }'], ['X-Forwarded-Host' => $site->domain])->assertOk()
            ->assertJsonPath('data.partnerCompanies.page', 2)
            ->assertJsonPath('data.partnerCompanies.lastPage', 3)
            ->assertJsonCount(9, 'data.partnerCompanies.items')
            ->assertJsonPath('data.partnerCompanies.items.0.name', 'Поставщик 10')
            ->assertJsonPath('data.partnerCompanies.items.8.name', 'Поставщик 18');
    }

    private function b2bViewer(Role $role): User
    {
        $user = User::create(['name' => 'Зритель каталога', 'email' => Str::uuid().'@example.com', 'password' => 'unused']);
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    private function directoryProfile(string $type, string $name, bool $published = true, Role $role = Role::Partner, string $status = 'approved'): \App\Models\PartnerProfile
    {
        $user = User::create(['name' => 'Данные аккаунта', 'email' => Str::uuid().'@example.com', 'password' => 'unused']);
        $user->forceFill(['role' => $role])->save();
        $company = $user->partnerProfile()->create([
            'partner_type' => $type, 'inn' => '000000000000', 'comment' => 'Личный комментарий',
        ]);
        $company->forceFill([
            'status' => $status, 'directory_name' => $name, 'directory_published_at' => $published ? now() : null,
            'directory_card' => ['description' => 'Делаем интерьерные фасады.', 'city' => 'Казань', 'email' => 'sales@example.com'],
        ])->save();

        return $company;
    }

    public function test_site_search_paths_exclude_hidden_categories_and_foreign_projects(): void
    {
        config(['templates' => [1 => ['pages' => ['/mebel/{category}' => [], '/mebel/{category}/{project}' => []]]]]);
        $license = $this->createLicense(['template_id' => 1]);
        $rubric = Rubric::create(['key' => (string) Str::ulid(), 'value' => 'Мебель', 'slug' => 'mebel', 'is_active' => true]);
        $category = Category::create(['key' => (string) Str::ulid(), 'rubric_id' => $rubric->id,
            'value' => 'Кухни', 'slug' => 'kuhni', 'is_active' => true, 'is_enabled' => true]);
        foreach (['shared' => null, 'own' => $license->id, 'foreign' => 'another-license'] as $slug => $owner) {
            MebelProject::create(['category_id' => $category->id, 'license_id' => $owner,
                'slug' => $slug, 'value' => $slug, 'is_active' => true]);
        }
        $paths = app(SiteSearch::class)->paths($license);
        $this->assertContains('/mebel/kuhni/shared', $paths);
        $this->assertContains('/mebel/kuhni/own', $paths);
        $this->assertNotContains('/mebel/kuhni/foreign', $paths);
        $license->catalog_settings = ['categories' => [$category->id => false]];
        $this->assertSame([], app(SiteSearch::class)->paths($license));
    }

    public function test_site_search_rejects_suspended_sites_even_with_cached_results(): void
    {
        $this->createLicense(['status' => 'suspended']);
        $this->expectException(GraphQLException::class);
        app(SearchSite::class)(null, ['query' => 'кухня'],
            $this->createContext(['X-Forwarded-Host' => 'example.com']), $this->createResolveInfo());
    }

    public function test_site_search_rate_limit_is_independent_for_each_client_ip(): void
    {
        config(['templates' => [1 => ['pages' => []]]]);
        $license = $this->createLicense(['template_id' => 1]);
        RateLimiter::hit('site-search:'.$license->id.':127.0.0.1', 60);
        for ($i = 1; $i < 60; $i++) {
            RateLimiter::hit('site-search:'.$license->id.':127.0.0.1', 60);
        }
        $search = app(SearchSite::class);
        $request = Request::create('/graphql', 'POST', [], [], [], ['REMOTE_ADDR' => '192.0.2.2']);
        $request->headers->set('X-Forwarded-Host', 'example.com');
        $context = $this->createMock(GraphQLContext::class);
        $context->method('request')->willReturn($request);
        $this->assertSame(0, $search(null, ['query' => 'кухня'], $context, $this->createResolveInfo())['total']);
        $this->expectException(GraphQLException::class);
        $this->expectExceptionMessage('Слишком много запросов');
        $search(null, ['query' => 'кухня'], $this->createContext(['X-Forwarded-Host' => 'example.com']), $this->createResolveInfo());
    }
}
