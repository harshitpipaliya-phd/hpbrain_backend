<?php

declare(strict_types=1);

namespace App\Domain\ExternalIntelligence;

/**
 * Curated World Bank Open Data indicators with free-text search.
 *
 * Keeps selection safe and discoverable offline while allowing custom valid
 * indicator codes (e.g. NY.GDP.MKTP.CD) when entered explicitly.
 */
final class WorldBankIndicators
{
    /** @var array<int, array{code: string, name: string, topic: string, unit: string, description: string}> */
    public const CURATED = [
        ['code' => 'NY.GDP.MKTP.CD', 'name' => 'GDP (current US$)', 'topic' => 'Economy & Growth', 'unit' => 'USD', 'description' => 'Gross domestic product at purchaser prices in current US dollars.'],
        ['code' => 'NY.GDP.MKTP.KD.ZG', 'name' => 'GDP growth (annual %)', 'topic' => 'Economy & Growth', 'unit' => '%', 'description' => 'Annual percentage growth rate of GDP at market prices based on constant local currency.'],
        ['code' => 'NY.GDP.PCAP.CD', 'name' => 'GDP per capita (current US$)', 'topic' => 'Economy & Growth', 'unit' => 'USD', 'description' => 'Gross domestic product divided by midyear population.'],
        ['code' => 'FP.CPI.TOTL.ZG', 'name' => 'Inflation, consumer prices (annual %)', 'topic' => 'Prices & Monetary', 'unit' => '%', 'description' => 'Annual percentage change in the cost to the average consumer of acquiring a basket of goods and services.'],
        ['code' => 'SL.UEM.TOTL.ZS', 'name' => 'Unemployment, total (% of total labor force)', 'topic' => 'Labor & Social', 'unit' => '%', 'description' => 'Share of the labor force that is without work but available for and seeking employment.'],
        ['code' => 'NE.EXP.GNFS.ZS', 'name' => 'Exports of goods and services (% of GDP)', 'topic' => 'Trade', 'unit' => '% of GDP', 'description' => 'Value of all goods and other market services provided to the rest of the world.'],
        ['code' => 'NE.IMP.GNFS.ZS', 'name' => 'Imports of goods and services (% of GDP)', 'topic' => 'Trade', 'unit' => '% of GDP', 'description' => 'Value of all goods and other market services received from the rest of the world.'],
        ['code' => 'BX.KLT.DINV.WD.GD.ZS', 'name' => 'Foreign direct investment, net inflows (% of GDP)', 'topic' => 'Trade & Capital', 'unit' => '% of GDP', 'description' => 'Net inflows of investment to acquire a lasting management interest in an enterprise.'],
        ['code' => 'BN.CAB.XOKA.GD.ZS', 'name' => 'Current account balance (% of GDP)', 'topic' => 'Trade & Capital', 'unit' => '% of GDP', 'description' => 'Sum of net exports of goods and services, net primary income, and net secondary income.'],
        ['code' => 'GC.DOD.TOTL.GD.ZS', 'name' => 'Central government debt, total (% of GDP)', 'topic' => 'Public Sector', 'unit' => '% of GDP', 'description' => 'Entire stock of direct government fixed-term contractual obligations to others outstanding on a particular date.'],
        ['code' => 'DT.DOD.DECT.CD', 'name' => 'External debt stocks, total (DOD, current US$)', 'topic' => 'Public Sector', 'unit' => 'USD', 'description' => 'Sum of public, publicly guaranteed, and private nonguaranteed long-term debt, IMF credit, and short-term debt.'],
        ['code' => 'FM.LBL.BMNY.GD.ZS', 'name' => 'Broad money (% of GDP)', 'topic' => 'Financial Sector', 'unit' => '% of GDP', 'description' => 'Sum of currency outside banks, demand deposits, and time/savings/foreign currency deposits.'],
        ['code' => 'PA.NUS.FCRF', 'name' => 'Official exchange rate (LCU per US$, period average)', 'topic' => 'Prices & Monetary', 'unit' => 'LCU/USD', 'description' => 'Exchange rate determined by national authorities or legally sanctioned exchange market.'],
        ['code' => 'SP.POP.TOTL', 'name' => 'Population, total', 'topic' => 'Demographics', 'unit' => 'people', 'description' => 'All residents regardless of legal status or citizenship.'],
        ['code' => 'SP.DYN.LE00.IN', 'name' => 'Life expectancy at birth, total (years)', 'topic' => 'Health', 'unit' => 'years', 'description' => 'Number of years a newborn infant would live if prevailing patterns of mortality stayed the same.'],
        ['code' => 'SE.ADT.LITR.ZS', 'name' => 'Literacy rate, adult total (% of people ages 15 and above)', 'topic' => 'Education', 'unit' => '%', 'description' => 'Percentage of people ages 15 and above who can both read and write with understanding.'],
        ['code' => 'EG.USE.ELEC.KH.PC', 'name' => 'Electric power consumption (kWh per capita)', 'topic' => 'Infrastructure', 'unit' => 'kWh', 'description' => 'Production of power plants and combined heat and power plants less transmission/distribution losses.'],
        ['code' => 'IT.NET.USER.ZS', 'name' => 'Individuals using the Internet (% of population)', 'topic' => 'Infrastructure', 'unit' => '%', 'description' => 'Individuals who have used the Internet from any location in the last 3 months.'],
        ['code' => 'LP.LPI.OVRL.XQ', 'name' => 'Logistics performance index: Overall (1=low to 5=high)', 'topic' => 'Trade & Logistics', 'unit' => 'score', 'description' => 'Comparative overall score of logistics friendliness across customs, infrastructure, and timeliness.'],
        ['code' => 'EN.ATM.CO2E.PC', 'name' => 'CO2 emissions (metric tons per capita)', 'topic' => 'Climate & Energy', 'unit' => 't/capita', 'description' => 'Carbon dioxide emissions stemming from the burning of fossil fuels and manufacture of cement.'],
        ['code' => 'NV.IND.TOTL.ZS', 'name' => 'Industry (including construction), value added (% of GDP)', 'topic' => 'Economy & Growth', 'unit' => '% of GDP', 'description' => 'Value added in mining, manufacturing, construction, electricity, water, and gas.'],
        ['code' => 'NV.AGR.TOTL.ZS', 'name' => 'Agriculture, forestry, and fishing, value added (% of GDP)', 'topic' => 'Economy & Growth', 'unit' => '% of GDP', 'description' => 'Net output of agriculture, forestry, hunting, and fishing sectors after adding up all outputs and subtracting intermediate inputs.'],
    ];

    /**
     * Searches curated World Bank indicators by code, name, topic, or description.
     *
     * @return array<int, array{code: string, name: string, topic: string, unit: string, description: string}>
     */
    public static function search(?string $query = null): array
    {
        $q = strtolower(trim((string) $query));

        if ($q === '') {
            return self::CURATED;
        }

        $terms = array_values(array_filter(preg_split('/\s+/', $q) ?: []));

        return array_values(array_filter(self::CURATED, static function (array $item) use ($terms): bool {
            $haystack = strtolower($item['code'].' '.$item['name'].' '.$item['topic'].' '.$item['description']);

            foreach ($terms as $term) {
                if (! str_contains($haystack, $term)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @return array{code: string, name: string, topic: string, unit: string, description: string}|null */
    public static function find(string $code): ?array
    {
        $upper = strtoupper(trim($code));

        foreach (self::CURATED as $item) {
            if (strtoupper($item['code']) === $upper) {
                return $item;
            }
        }

        return null;
    }
}
