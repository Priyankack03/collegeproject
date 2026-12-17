<?php

declare(strict_types=1);

namespace App\Constants;

final class BusRouteCatalog
{
    public const ALUR_ROUTE_NAME = 'GMIT – Alur Route';
    public const ALUR_ROUTE_STOPS =
        'GMIT (Departure) → Alur Hatti → Alur → Mallapura → Kadajji → Putaknal → Bethur → Petrol Bunk → Basapura Cross → Ganesh Bhavan → Sulthan Gold Palace → GMIT (Arrival)';

    public const BUDIHAL_ROUTE_NAME = 'GMIT – Budihal Route';
    public const BUDIHAL_ROUTE_STOPS =
        'GMIT (Departure) → Budihal → Devarhatti → Kadlebalu → Amrutnagar → B Kalpanahalli → Bethur → Petrol Bunk → Basapura Cross → Ganesh Bhavan → Sulthan Gold Palace → GMIT (Arrival)';

    public const BELLUDI_ROUTE_NAME = 'GMIT – Belludi Route';
    public const BELLUDI_ROUTE_STOPS =
        'GMIT (Departure) → Belludi → Bypass → Vidyanagar Petrol Bunk → Srikanth Talkies → Shivamogga Circle → Harapanahalli Circle → KSRTC Bus Stand → Reliance Petrol Bunk → Railway Gate → Doddabathi → GMIT (Arrival)';

    public const GUTTUR_ROUTE_NAME = 'GMIT – Guttur Route';
    public const GUTTUR_ROUTE_STOPS =
        'GMIT (Departure) → Guttur → St. Johns School → Mysore Kirloskar Ltd. → A.K. Colony → Harapanahalli Circle → KSRTC Bus Stand → Reliance Petrol Bunk → Railway Gate → Amaravathi → Court → Doddabathi → GMIT (Arrival)';

    public const KUMARAPATNAM_ROUTE_NAME = 'GMIT – Kumarapatnam Route';
    public const KUMARAPATNAM_ROUTE_STOPS =
        'GMIT (Departure) → Kumarapatnam → Raghavendra Temple → Harapanahalli Circle → KSRTC Bus Stand → Reliance Petrol Bunk → Railway Gate → Doddabathi → GMIT (Arrival)';

    public const BASAPUR_ROUTE_NAME = 'GMIT – Basapur Route';
    public const BASAPUR_ROUTE_STOPS =
        'GMIT (Departure) → Anjaneya Temple → SBI ATM → Ninchana School → Society → KSS College → Durgambika School → Chikkamani Badavane → GMIT (Arrival)';

    public const BHAGIRATHI_RAMANAGARA_ROUTE_NAME = 'GMIT – Bhagirathi Circle / Ramanagara Route';
    public const BHAGIRATHI_RAMANAGARA_ROUTE_STOPS =
        'GMIT (Departure) – 7:00 AM → Bhagirathi Circle – 7:17 AM → Kalidasa Circle – 7:20 AM → D R Circle – 7:22 AM → Saibaba Temple – 7:23 AM → SS Hospital – 7:25 AM → Ramanagara – 7:30 AM → GMIT (Arrival) – 7:50 AM';

    public const NITTUVALLI_VIDYANAGAR_ROUTE_NAME = 'GMIT – Nittuvalli / Vidyanagar Route';
    public const NITTUVALLI_VIDYANAGAR_ROUTE_STOPS =
        'GMIT (Departure) → Stadium → Nittuvalli Circle → Govt. ITI College → More Shop → Vani Ricemill → Syndicate Bank → Ganesha Temple → Vidyanagar 6th Bus Stop → Vidyanagar 5th Bus Stop → Anjaneya Temple → Eshwara Temple → Vidyanagar 2nd Bus Stop → Vidyanagar 1st Bus Stop → Nuthan College → SRP School → GMIT (Arrival)';

    public const AVARAGERE_ROUTE_NAME = 'GMIT – Avaragere Route';
    public const AVARAGERE_ROUTE_STOPS =
        'GMIT (Departure) → Ganesha Temple → Avaragere → DCM → KSRTC Bus Stand → Sulthan Gold Palace → Ahaar 2000 → High School Field → Aruna Talkies → Vinobhanagar → Pooja Hotel → LIC Office Branch 2 → GMIT (Arrival)';

    public const SHAMANUR_SS_LAYOUT_ROUTE_NAME = 'GMIT – Shamanur / SS Layout Route';
    public const SHAMANUR_SS_LAYOUT_ROUTE_STOPS =
        'GMIT (Departure) → Water Tank → Roti Ghar → Venkateshwara Temple → Boys Hostel Road → Anjaneya Temple → Bhadra PU College → Canara Bank → BIET Backside Gate → Shamanur → Batli Building → Bapuji Kalyana Mantapa → MBA College Cross → SS Layout → Bhantrubhavana → GMIT (Arrival)';

    public const RING_ROAD_VINOBHANAGAR_ROUTE_NAME = 'GMIT – Ring Road / Vinobhanagar Route';
    public const RING_ROAD_VINOBHANAGAR_ROUTE_STOPS =
        'GMIT (Departure) → Ring Road Circle → Perfect Driving School → Soukhyada Hospital → Water Tank → Gundi Circle → Vidyarthi Bhavan → KEB Circle → Jayadeva Circle → High School Field → Aruna Talkies → Vinobhanagar → Pooja Hotel → LIC Office Branch 2 → GMIT (Arrival)';

    public const KONDAJJI_ROUTE_NAME = 'GMIT – Kondajji Route';
    public const KONDAJJI_ROUTE_STOPS =
        'GMIT (Departure) → Kondajji → Kakkargolla → Avaragolla → Yeragunti → Ashok Nagara → RTO Office → Medplus → Sibara → Shivali Talkies → New Court → LIC Office → GMIT (Arrival)';

    /** @var array<string, string> */
    public const ROUTES = [
        self::ALUR_ROUTE_NAME => self::ALUR_ROUTE_STOPS,
        self::BUDIHAL_ROUTE_NAME => self::BUDIHAL_ROUTE_STOPS,
        self::BELLUDI_ROUTE_NAME => self::BELLUDI_ROUTE_STOPS,
        self::GUTTUR_ROUTE_NAME => self::GUTTUR_ROUTE_STOPS,
        self::KUMARAPATNAM_ROUTE_NAME => self::KUMARAPATNAM_ROUTE_STOPS,
        self::BASAPUR_ROUTE_NAME => self::BASAPUR_ROUTE_STOPS,
        self::BHAGIRATHI_RAMANAGARA_ROUTE_NAME => self::BHAGIRATHI_RAMANAGARA_ROUTE_STOPS,
        self::NITTUVALLI_VIDYANAGAR_ROUTE_NAME => self::NITTUVALLI_VIDYANAGAR_ROUTE_STOPS,
        self::AVARAGERE_ROUTE_NAME => self::AVARAGERE_ROUTE_STOPS,
        self::SHAMANUR_SS_LAYOUT_ROUTE_NAME => self::SHAMANUR_SS_LAYOUT_ROUTE_STOPS,
        self::RING_ROAD_VINOBHANAGAR_ROUTE_NAME => self::RING_ROAD_VINOBHANAGAR_ROUTE_STOPS,
        self::KONDAJJI_ROUTE_NAME => self::KONDAJJI_ROUTE_STOPS,
    ];

    public static function normalizeRoute(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $t = trim($raw);
        if ($t === '') {
            return null;
        }
        if (array_key_exists($t, self::ROUTES)) {
            return $t;
        }
        if (str_contains($t, 'Alur')) return self::ALUR_ROUTE_NAME;
        if (str_contains($t, 'Budihal')) return self::BUDIHAL_ROUTE_NAME;
        if (str_contains($t, 'Belludi')) return self::BELLUDI_ROUTE_NAME;
        if (str_contains($t, 'Guttur')) return self::GUTTUR_ROUTE_NAME;
        if (str_contains($t, 'Kumarapatnam')) return self::KUMARAPATNAM_ROUTE_NAME;
        if (str_contains($t, 'Basapur')) return self::BASAPUR_ROUTE_NAME;
        if (str_contains($t, 'Bhagirathi') || str_contains($t, 'Ramanagara')) return self::BHAGIRATHI_RAMANAGARA_ROUTE_NAME;
        if (str_contains($t, 'Nittuvalli')) return self::NITTUVALLI_VIDYANAGAR_ROUTE_NAME;
        if (str_contains($t, 'Avaragere')) return self::AVARAGERE_ROUTE_NAME;
        if (str_contains($t, 'Shamanur') || str_contains($t, 'SS Layout')) return self::SHAMANUR_SS_LAYOUT_ROUTE_NAME;
        if (str_contains($t, 'Ring Road')) return self::RING_ROAD_VINOBHANAGAR_ROUTE_NAME;
        if (str_contains($t, 'Kondajji')) return self::KONDAJJI_ROUTE_NAME;
        return null;
    }

    public static function stopsFor(?string $routeName): ?string
    {
        $norm = self::normalizeRoute($routeName);
        return $norm !== null ? self::ROUTES[$norm] : null;
    }
}
