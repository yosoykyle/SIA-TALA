<?php

namespace Tests\Feature;

use App\Actions\Authentication\TalaAppAuthentication;
use App\Actions\Authentication\WorkspaceContextResolver;
use App\Actions\PublicContent\ManageCampusPhotos;
use App\Filament\Resources\CampusPhotos\CampusPhotoResource;
use App\Filament\Resources\CampusPhotos\Pages\ListCampusPhotos;
use App\Models\CampusPhoto;
use App\Models\User;
use App\Support\AuthBannerMedia;
use App\Support\CampusGallery;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CampusPhotoGalleryTest extends TestCase
{
    use DatabaseTransactions;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        CampusPhoto::query()->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('manage-public-notices', 'web');
        Role::findOrCreate(User::StaffRoleSystemSuperAdmin, 'web')->givePermissionTo('manage-public-notices');
        Role::findOrCreate(User::StaffRoleRegistrar, 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->administrator = User::factory()->create();
        $this->administrator->assignRole(User::StaffRoleSystemSuperAdmin);
        $provider = app(TalaAppAuthentication::class);
        $provider->saveSecret($this->administrator, $provider->generateSecret());
        $this->administrator->forceFill(['two_factor_recovery_codes_acknowledged_at' => now()])->save();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_landing_and_every_sign_in_panel_share_the_managed_photos_in_order(): void
    {
        $second = $this->photo('Second <photo>', 2);
        $first = $this->photo('Computer laboratory', 1);
        $hidden = $this->photo('Hidden room', 3, false);

        foreach (['admin.webp', 'student.webp', 'applicant.webp'] as $preferred) {
            $this->assertSame([$first->url(), $second->url()], array_column(CampusGallery::slides($preferred), 'url'));
        }

        $this->get('/')->assertOk()
            ->assertSeeInOrder([e($first->url()), 'Computer laboratory', e($second->url())], false)
            ->assertSee('Second &lt;photo&gt;', false)
            ->assertDontSee('Hidden room')
            ->assertDontSee('images/auth/', false);

        $signIn = (string) $this->get(route('public.sign-in'))->assertOk()->getContent();
        $this->assertSame(1, preg_match("/data-slides='([^']*)'/", $signIn, $matches));
        $this->assertSame([$first->url(), $second->url()], json_decode($matches[1], true));
        $this->assertNotContains($hidden->url(), json_decode($matches[1], true));
    }

    public function test_default_photos_return_when_nothing_managed_can_be_shown(): void
    {
        $defaults = AuthBannerMedia::slides('student.webp');
        $this->assertSame($defaults, CampusGallery::slides('student.webp'));

        $this->photo('Hidden', 1, false);
        $missing = $this->photo('Missing file', 2);
        Storage::disk('local')->delete($missing->path);
        CampusPhoto::factory()->create(['path' => '../.env']);
        $this->assertSame($defaults, CampusGallery::slides('student.webp'));

        config(['database.connections.broken' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'none', 'username' => 'none', 'password' => '']]);
        $default = config('database.default');
        $this->app['db']->setDefaultConnection('broken');

        try {
            $this->assertSame($defaults, CampusGallery::slides('student.webp'));
        } finally {
            $this->app['db']->setDefaultConnection($default);
        }
    }

    public function test_upload_is_reencoded_resized_and_stripped_of_embedded_data(): void
    {
        $jpeg = $this->jpeg(2400, 1600);
        $withMetadata = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', 2 + strlen('Exif GPS-SECRET-94')).'Exif GPS-SECRET-94'.substr($jpeg, 2);
        $this->assertStringContainsString('GPS-SECRET-94', $withMetadata);

        $photo = app(ManageCampusPhotos::class)->create($this->administrator, UploadedFile::fake()->createWithContent('campus.jpg', $withMetadata), ['description' => ' Front gate ']);

        $stored = Storage::disk('local')->get($photo->path);
        $this->assertTrue($photo->hasManagedPath());
        $this->assertSame('Front gate', $photo->description);
        $this->assertSame([1920, 1280, 'image/webp'], [getimagesizefromstring($stored)[0], getimagesizefromstring($stored)[1], getimagesizefromstring($stored)['mime']]);
        $this->assertStringNotContainsString('GPS-SECRET-94', $stored);
        $this->assertTrue(Activity::query()->where('subject_type', CampusPhoto::class)->where('subject_id', $photo->id)->where('event', 'created')->exists());
    }

    /** @return array<string, array{string, string}> */
    public static function unsafeUploads(): array
    {
        return [
            'svg' => ['photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
            'php disguised as jpg' => ['photo.jpg', '<?php echo 1;'],
            'html disguised as png' => ['photo.png', '<html><script>alert(1)</script></html>'],
            'truncated jpg header' => ['photo.jpg', "\xFF\xD8\xFF\xE0broken"],
        ];
    }

    #[DataProvider('unsafeUploads')]
    public function test_unsafe_files_are_rejected_and_leave_nothing_behind(string $name, string $contents): void
    {
        try {
            app(ManageCampusPhotos::class)->create($this->administrator, UploadedFile::fake()->createWithContent($name, $contents), ['description' => 'Unsafe']);
            $this->fail('The unsafe upload was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('image', $exception->errors());
        }

        $this->assertSame(0, CampusPhoto::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('campus-photos'));
    }

    public function test_small_photos_missing_descriptions_and_an_eleventh_photo_are_rejected(): void
    {
        $manage = app(ManageCampusPhotos::class);
        $attempt = function (string $contents, string $description) use ($manage): array {
            try {
                $manage->create($this->administrator, UploadedFile::fake()->createWithContent('a.jpg', $contents), ['description' => $description]);

                return [];
            } catch (ValidationException $exception) {
                return array_keys($exception->errors());
            }
        };

        $this->assertSame(['image'], $attempt($this->jpeg(799, 600), 'Small'));
        $this->assertSame(['description'], $attempt($this->jpeg(900, 600), ''));

        CampusPhoto::factory()->count(CampusPhoto::MaximumPhotos)->create();
        $this->assertSame(['image'], $attempt($this->jpeg(900, 600), 'Eleventh'));
        $this->assertSame([], Storage::disk('local')->allFiles('campus-photos'));
    }

    public function test_hidden_photos_are_private_and_public_photos_are_served_safely(): void
    {
        $visible = $this->photo('Visible', 1);
        $hidden = $this->photo('Hidden', 2, false);
        $outside = CampusPhoto::factory()->create(['path' => 'profile-photos/1/private.webp']);
        Storage::disk('local')->put('profile-photos/1/private.webp', 'private');

        $this->get($visible->url())->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($hidden->url())->assertNotFound();
        $this->get($outside->url())->assertNotFound();

        $registrar = User::factory()->create();
        $registrar->assignRole(User::StaffRoleRegistrar);
        $this->actingAs($registrar)->get($hidden->url())->assertNotFound();
        $this->actingAs($this->administrator)->get($hidden->url())->assertOk();
    }

    public function test_only_public_content_administrators_can_change_the_gallery(): void
    {
        $registrar = User::factory()->create();
        $registrar->assignRole(User::StaffRoleRegistrar);
        $photo = $this->photo('Protected', 1);
        $manage = app(ManageCampusPhotos::class);

        foreach ([
            fn () => $manage->create($registrar, UploadedFile::fake()->createWithContent('a.jpg', $this->jpeg(900, 600)), ['description' => 'No']),
            fn () => $manage->update($photo, $registrar, ['description' => 'No']),
            fn () => $manage->setVisibility($photo, $registrar, false),
            fn () => $manage->reorder([$photo->id], $registrar),
            fn () => $manage->delete($photo, $registrar),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An unauthorized change was accepted.');
            } catch (AuthorizationException) {
                $this->assertSame('Protected', $photo->fresh()->description);
            }
        }

        $this->actingAs($registrar);
        $this->assertFalse(CampusPhotoResource::canAccess());
    }

    public function test_staff_screen_adds_edits_hides_reorders_and_deletes(): void
    {
        $this->actingAs($this->administrator)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);

        Livewire::test(ListCampusPhotos::class)
            ->assertSee('Default school photos are showing')
            ->callAction(TestAction::make('create')->table(), data: [
                'image' => UploadedFile::fake()->createWithContent('gate.jpg', $this->jpeg(1200, 800)),
                'description' => 'Front gate',
                'is_visible' => true,
            ])
            ->assertHasNoFormErrors();
        $photo = CampusPhoto::query()->sole();
        $original = $photo->path;
        $other = $this->photo('Library', 2);

        Livewire::test(ListCampusPhotos::class)
            ->callAction(TestAction::make('edit')->table($photo), data: ['description' => 'Main gate', 'is_visible' => true])
            ->assertHasNoFormErrors();
        $this->assertSame(['Main gate', $original], [$photo->fresh()->description, $photo->fresh()->path]);

        Livewire::test(ListCampusPhotos::class)->callAction(TestAction::make('toggleVisibility')->table($photo));
        $this->assertFalse($photo->fresh()->is_visible);

        Livewire::test(ListCampusPhotos::class)->call('reorderTable', [(string) $other->id, (string) $photo->id]);
        $this->assertSame([$other->id, $photo->id], CampusPhoto::query()->ordered()->pluck('id')->all());

        Livewire::test(ListCampusPhotos::class)->callAction(TestAction::make('delete')->table($photo));
        $this->assertModelMissing($photo);
        Storage::disk('local')->assertMissing($original);
        Storage::disk('local')->assertExists($other->path);
    }

    public function test_tiles_filter_shown_and_hidden_photos_and_report_capacity(): void
    {
        $this->actingAs($this->administrator)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        $shown = $this->photo('Shown room', 1);
        $hidden = $this->photo('Hidden room', 2, false);

        Livewire::test(ListCampusPhotos::class)
            ->assertCanSeeTableRecords([$shown, $hidden])
            ->assertSee('2 of 10 used')
            ->assertSeeHtml('wire:click.prevent="setVisibility(&#039;shown&#039;)"')
            ->call('setVisibility', 'shown')
            ->assertSet('visibility', 'shown')
            ->assertCanSeeTableRecords([$shown])
            ->assertCanNotSeeTableRecords([$hidden])
            ->call('setVisibility', 'hidden')
            ->assertSet('visibility', 'hidden')
            ->assertCanSeeTableRecords([$hidden])
            ->assertCanNotSeeTableRecords([$shown])
            ->call('setVisibility', 'all')
            ->assertSet('visibility', 'all')
            ->assertCanSeeTableRecords([$shown, $hidden]);
        Livewire::withQueryParams(['show' => 'shown'])->test(ListCampusPhotos::class)->assertCanSeeTableRecords([$shown])->assertCanNotSeeTableRecords([$hidden]);
        Livewire::withQueryParams(['show' => 'hidden'])->test(ListCampusPhotos::class)
            ->assertCanSeeTableRecords([$hidden])->assertCanNotSeeTableRecords([$shown])
            ->assertActionHidden(TestAction::make('moveEarlier')->table($hidden));
        Livewire::withQueryParams(['show' => 'invented'])->test(ListCampusPhotos::class)->assertCanSeeTableRecords([$shown, $hidden]);

        $shown->delete();
        Livewire::withQueryParams(['show' => 'shown'])->test(ListCampusPhotos::class)->assertSee('No photos are shown');
    }

    public function test_dropping_a_photo_where_it_started_announces_nothing(): void
    {
        $this->actingAs($this->administrator)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        $first = $this->photo('First', 1);
        $second = $this->photo('Second', 2);

        Livewire::test(ListCampusPhotos::class)->call('reorderTable', [(string) $first->id, (string) $second->id])->assertNotNotified('Photo order updated');
        Livewire::test(ListCampusPhotos::class)->call('reorderTable', [(string) $second->id, (string) $first->id])->assertNotified('Photo order updated');
    }

    public function test_photos_move_one_step_without_dragging_and_stop_at_the_edges(): void
    {
        $this->actingAs($this->administrator)->withSession([WorkspaceContextResolver::SessionKey => User::StaffRoleSystemSuperAdmin]);
        $first = $this->photo('First', 1);
        $second = $this->photo('Second', 2);
        $order = fn (): array => CampusPhoto::query()->ordered()->pluck('id')->all();

        Livewire::test(ListCampusPhotos::class)->callAction(TestAction::make('moveEarlier')->table($second));
        $this->assertSame([$second->id, $first->id], $order());

        Livewire::test(ListCampusPhotos::class)->callAction(TestAction::make('moveEarlier')->table($second));
        $this->assertSame([$second->id, $first->id], $order());

        Livewire::test(ListCampusPhotos::class)->callAction(TestAction::make('moveLater')->table($second));
        $this->assertSame([$first->id, $second->id], $order());
    }

    public function test_replacing_a_photo_changes_its_address_and_removes_the_old_file(): void
    {
        $photo = $this->photo('Old', 1);
        $oldPath = $photo->path;
        $oldUrl = $photo->url();

        $saved = app(ManageCampusPhotos::class)->update($photo, $this->administrator, ['description' => 'New'], UploadedFile::fake()->createWithContent('new.jpg', $this->jpeg(900, 600)));

        $this->assertNotSame($oldUrl, $saved->url());
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($saved->path);
    }

    private function photo(string $description, int $order, bool $visible = true): CampusPhoto
    {
        $photo = CampusPhoto::factory()->create(['description' => $description, 'sort_order' => $order, 'is_visible' => $visible]);
        Storage::disk('local')->put($photo->path, 'image');

        return $photo;
    }

    private function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
