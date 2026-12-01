<?php

namespace Tests\Feature;

use App\Console\Commands\ImportPsgcLocations;
use App\Filament\Applicant\Pages\Application;
use App\Models\AdmissionApplication;
use App\Models\AdmissionCycle;
use App\Models\PsgcLocation;
use App\Models\Term;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PsgcAddressTest extends TestCase
{
    use DatabaseTransactions;

    public function test_import_groups_metro_manila_and_links_every_barangay_to_its_city(): void
    {
        PsgcLocation::factory()->create(['code' => '999999999', 'name' => 'Stale place']);
        Http::fake(fn ($request) => Http::response($this->psgcFile(basename(parse_url($request->url(), PHP_URL_PATH), '.json'))));

        $this->artisan('tala:psgc:import')
            ->expectsOutputToContain('Loaded 2 provinces, 3 cities and municipalities, and 3 barangays.')
            ->expectsOutputToContain('1 barangays had no matching city or municipality')
            ->assertSuccessful();

        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), ImportPsgcLocations::DefaultSource.'/'));
        $this->assertDatabaseMissing('psgc_locations', ['code' => '999999999']);
        $this->assertSame(['043400000' => 'Laguna', '130000000' => 'Metro Manila'], PsgcLocation::provinceOptions());
        $this->assertSame(['133900000' => 'City of Manila'], PsgcLocation::cityMunicipalityOptions('130000000'));
        $this->assertSame(['133908001' => 'Barangay 659'], PsgcLocation::barangayOptions('133900000'));
        $this->assertSame(PsgcLocation::LevelMunicipality, PsgcLocation::query()->find('043404000')->level);
        $this->assertSame('1380608001', PsgcLocation::query()->find('133908001')->psgc_10_digit_code);
    }

    public function test_a_failed_download_keeps_the_current_list(): void
    {
        PsgcLocation::factory()->create(['code' => '043400000', 'name' => 'Laguna']);
        Http::fake(['*' => Http::response('Unavailable', 503)]);

        $this->artisan('tala:psgc:import')
            ->expectsOutputToContain('Could not read regions.json from the PSGC source. Nothing was changed.')
            ->assertFailed();

        $this->assertDatabaseHas('psgc_locations', ['code' => '043400000']);
    }

    public function test_the_form_offers_linked_address_dropdowns_that_fill_the_saved_names(): void
    {
        [$laguna, $sanPedro, $barangay] = $this->lagunaAddress();
        $metroManila = PsgcLocation::factory()->create(['code' => '130000000', 'name' => 'Metro Manila', 'region_code' => '130000000']);
        [$application, $applicant] = $this->draft();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        Livewire::actingAs($applicant)->test(Application::class, ['sourceApplicationId' => $application->id])
            ->assertFormFieldExists('address_province_code')
            ->fillForm(['address_province_code' => $laguna->code])
            ->assertSchemaStateSet(['current_province' => 'Laguna'])
            ->fillForm(['address_city_code' => $sanPedro->code])
            ->fillForm(['address_barangay_code' => $barangay->code])
            ->assertSchemaStateSet(['current_city_municipality' => 'City of San Pedro', 'current_barangay' => 'Landayan'])
            ->fillForm(['address_province_code' => $metroManila->code])
            ->assertSchemaStateSet(['current_province' => 'Metro Manila', 'current_city_municipality' => null, 'address_city_code' => null, 'current_barangay' => null]);
    }

    public function test_a_saved_address_reopens_with_its_dropdowns_filled(): void
    {
        [$laguna, $sanPedro, $barangay] = $this->lagunaAddress();
        [$application, $applicant] = $this->draft();
        $application->update(['current_province' => 'Laguna', 'current_city_municipality' => 'City of San Pedro', 'current_barangay' => 'Landayan']);
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        Livewire::actingAs($applicant)->test(Application::class, ['sourceApplicationId' => $application->id])
            ->assertSchemaStateSet([
                'address_province_code' => $laguna->code,
                'address_city_code' => $sanPedro->code,
                'address_barangay_code' => $barangay->code,
            ]);
    }

    public function test_the_form_keeps_text_fields_until_the_list_is_imported(): void
    {
        PsgcLocation::query()->delete();
        [$application, $applicant] = $this->draft();
        Filament::setCurrentPanel(Filament::getPanel('applicant'));

        Livewire::actingAs($applicant)->test(Application::class, ['sourceApplicationId' => $application->id])
            ->assertFormFieldDoesNotExist('address_province_code')
            ->assertFormFieldExists('current_province');
    }

    /** @return array{0: PsgcLocation, 1: PsgcLocation, 2: PsgcLocation} */
    private function lagunaAddress(): array
    {
        PsgcLocation::query()->delete();
        $laguna = PsgcLocation::factory()->province()->create(['code' => '043400000', 'name' => 'Laguna']);
        $sanPedro = PsgcLocation::factory()->city($laguna)->create(['code' => '043425000', 'name' => 'City of San Pedro']);
        $barangay = PsgcLocation::factory()->barangay($sanPedro)->create(['code' => '043425012', 'name' => 'Landayan']);

        return [$laguna, $sanPedro, $barangay];
    }

    /** @return array{0: AdmissionApplication, 1: User} */
    private function draft(): array
    {
        Role::findOrCreate('applicant', 'web');
        $applicant = User::factory()->create(['status' => User::StatusActive]);
        $applicant->assignRole('applicant');
        $cycle = AdmissionCycle::factory()->published()->create(['term_id' => Term::factory()->create()->id, 'opens_at' => now()->subDay(), 'closes_at' => now()->addDay()]);
        $application = AdmissionApplication::factory()->create(['user_id' => $applicant->id, 'admission_cycle_id' => $cycle->id]);

        return [$application, $applicant];
    }

    /** @return list<array<string, mixed>> */
    private function psgcFile(string $file): array
    {
        return match ($file) {
            'regions' => [['code' => '130000000', 'name' => 'National Capital Region (NCR)'], ['code' => '040000000', 'name' => 'CALABARZON']],
            'provinces' => [['code' => '043400000', 'name' => 'Laguna', 'regionCode' => '040000000', 'psgc10DigitCode' => '0403400000']],
            'cities-municipalities' => [
                ['code' => '133900000', 'name' => 'City of Manila', 'isCity' => true, 'provinceCode' => false, 'regionCode' => '130000000', 'psgc10DigitCode' => '1380600000'],
                ['code' => '043425000', 'name' => 'City of San Pedro', 'isCity' => true, 'provinceCode' => '043400000', 'regionCode' => '040000000', 'psgc10DigitCode' => '0403425000'],
                ['code' => '043404000', 'name' => 'Bay', 'isCity' => false, 'provinceCode' => '043400000', 'regionCode' => '040000000', 'psgc10DigitCode' => '0403404000'],
            ],
            'barangays' => [
                ['code' => '133908001', 'name' => 'Barangay 659', 'subMunicipalityCode' => '133908000', 'cityCode' => '133900000', 'municipalityCode' => false, 'regionCode' => '130000000', 'psgc10DigitCode' => '1380608001'],
                ['code' => '043425012', 'name' => 'Landayan', 'cityCode' => '043425000', 'municipalityCode' => false, 'regionCode' => '040000000', 'psgc10DigitCode' => '0403425012'],
                ['code' => '043404001', 'name' => 'Bitin', 'cityCode' => false, 'municipalityCode' => '043404000', 'regionCode' => '040000000', 'psgc10DigitCode' => '0403404001'],
                ['code' => '999900001', 'name' => 'Orphan', 'cityCode' => '999900000', 'municipalityCode' => false, 'regionCode' => '040000000', 'psgc10DigitCode' => ''],
            ],
            default => [],
        };
    }
}
