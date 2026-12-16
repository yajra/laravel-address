<?php

namespace Yajra\Address\Seeders;

use Illuminate\Database\Seeder;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Reader\Exception\ReaderNotOpenedException;
use OpenSpout\Reader\XLSX\Reader;
use Yajra\Address\Entities\Barangay;
use Yajra\Address\Entities\City;
use Yajra\Address\Entities\Province;
use Yajra\Address\Entities\Region;

class AddressSeeder extends Seeder
{
    /**
     * @throws IOException
     * @throws UnsupportedTypeException
     * @throws ReaderNotOpenedException
     */
    public function run(): void
    {
        $publication = config('address.publication.path', __DIR__.'/publication/PSGC-3Q-2024-Publication-Datafile.xlsx');
        $sheet = config('address.publication.sheet', 4);

        $regions = [];
        $provinces = [];
        $cities = [];
        $barangays = [];

        $this->command->info(sprintf('Parsing PSA official PSGC publication (%s).', $publication));

        $reader = new Reader;
        $reader->open($publication);

        try {
            foreach ($reader->getSheetIterator() as $number => $sheetItem) {
                $matches = is_numeric($sheet)
                    ? $number === (int) $sheet
                    : $sheetItem->getName() === $sheet;

                if (! $matches) {
                    continue;
                }

                $headerRow = null;
                foreach ($sheetItem->getRowIterator() as $row) {
                    $rowData = $row->toArray();

                    if ($headerRow === null) {
                        $headerRow = $rowData;

                        continue;
                    }

                    $width = count($headerRow);
                    if (count($rowData) !== $width) {
                        $rowData = array_pad(array_slice($rowData, 0, $width), $width, '');
                    }

                    /** @var array<string, string> $line */
                    $line = array_combine($headerRow, $rowData);

                    $attributes = [];
                    $attributes['code'] = $line['10-digit PSGC'];
                    $attributes['correspondence_code'] = $line['Correspondence Code'];
                    $attributes['name'] = trim($line['Name']);
                    $attributes['region_id'] = substr($attributes['code'], 0, 2);
                    $geographicLevel = $line['Geographic Level'];
                    $cityClass = $line['City Class'];

                    if ($this->hasOwnProvince($geographicLevel, $attributes['region_id'], $cityClass)) {
                        $attributes['province_id'] = substr($attributes['code'], 0, 5);
                        $name = trim($line['Name']);

                        $provinces[] = [...$attributes, 'name' => $name];
                    }

                    switch ($geographicLevel) {
                        case 'Reg':
                            $regions[] = $attributes;
                            break;

                        case 'Dist':
                        case 'Prov':
                        case '':
                            $attributes['province_id'] = substr($attributes['code'], 0, 5);

                            $provinces[] = $attributes;
                            break;

                        case 'Bgy':
                            $attributes['province_id'] = substr($attributes['code'], 0, 5);
                            $attributes['city_id'] = substr($attributes['code'], 0, 7);

                            $barangays[] = $attributes;
                            break;

                        default: // City, SubMun, Mun
                            // Do not insert City of Manila
                            if ($attributes['code'] === '1380600000') {
                                break;
                            }

                            $attributes['province_id'] = substr($attributes['code'], 0, 5);
                            $attributes['city_id'] = substr($attributes['code'], 0, 7);

                            $name = str_replace('City of ', '', $attributes['name']);

                            $cities[] = [...$attributes, 'name' => $name];
                            break;
                    }
                }

                break;
            }
        } finally {
            $reader->close();
        }

        $this->command->info(sprintf('Seeding %s regions.', count($regions)));
        $region = config('address.models.region', Region::class);
        $region::query()->insert($regions);

        $this->command->info(sprintf('Seeding %s provinces.', count($provinces)));
        $province = config('address.models.province', Province::class);
        foreach (array_chunk($provinces, 500) as $chunk) {
            $province::query()->insert($chunk);
        }

        $city = config('address.models.city', City::class);
        $this->command->info(sprintf('Seeding %s cities & municipalities.', count($cities)));
        foreach (array_chunk($cities, 500) as $chunk) {
            $city::query()->insert($chunk);
        }

        $this->command->info(sprintf('Seeding %s barangays.', count($barangays)));
        $barangay = config('address.models.barangay', Barangay::class);
        foreach (array_chunk($barangays, 500) as $chunk) {
            $barangay::query()->insert($chunk);
        }
    }

    protected function isMunicipalityInNCR(string $geographicLevel, string $regionId): bool
    {
        return in_array($geographicLevel, ['City', 'Mun']) && $regionId === '13';
    }

    protected function isHUC(string $geographicLevel, string $cityClass): bool
    {
        return $geographicLevel === 'City' && $cityClass === 'HUC';
    }

    protected function hasOwnProvince(string $geographicLevel, string $regionId, string $cityClass): bool
    {
        return $this->isMunicipalityInNCR($geographicLevel, $regionId)
            || $this->isHUC($geographicLevel, $cityClass);
    }
}
