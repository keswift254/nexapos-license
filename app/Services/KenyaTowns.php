<?php

declare(strict_types=1);

namespace License\Services;

/**
 * Kenyan towns by county, for the shop's delivery choice (owner 2026-12-21: "add all Kenyan towns" in delivery).
 * The customer chooses their town; the fee is the owner's fee for that town, else (for a place the owner wrote as a county,
 * like Makueni, or for the cities Nairobi and Mombasa) the county's fee, else the owner confirms the fee first.
 * Each county's first town is its main town. A town name appears once in the whole list.
 */
final class KenyaTowns
{
    /** Counties whose whole area is the one city: a fee for the city covers all its areas. */
    public const CITY_COUNTIES = ['Nairobi', 'Mombasa'];

    public const BY_COUNTY = [
        'Nairobi' => ['Nairobi', 'Westlands', 'Parklands', 'Kilimani', 'Kileleshwa', 'Lavington', 'Upper Hill', 'Industrial Area', 'South B', 'South C',
            'Lang\'ata', 'Karen', 'Kibera', 'Dagoretti', 'Kawangware', 'Kangemi', 'Runda', 'Gigiri', 'Muthaiga', 'Ngara', 'Pangani', 'Eastleigh',
            'Kasarani', 'Roysambu', 'Zimmerman', 'Kahawa West', 'Buruburu', 'Donholm', 'Umoja', 'Kayole', 'Embakasi', 'Utawala', 'Ruai'],
        'Mombasa' => ['Mombasa', 'Nyali', 'Bamburi', 'Shanzu', 'Kisauni', 'Likoni', 'Changamwe', 'Mikindani'],
        'Kwale' => ['Kwale', 'Ukunda', 'Diani', 'Msambweni', 'Kinango', 'Lunga Lunga', 'Shimoni'],
        'Kilifi' => ['Kilifi', 'Malindi', 'Mtwapa', 'Watamu', 'Mariakani', 'Kaloleni', 'Mazeras'],
        'Tana River' => ['Hola', 'Garsen', 'Bura', 'Madogo'],
        'Lamu' => ['Lamu', 'Mpeketoni', 'Witu', 'Mokowe'],
        'Taita-Taveta' => ['Voi', 'Wundanyi', 'Taveta', 'Mwatate', 'Maungu'],
        'Garissa' => ['Garissa', 'Dadaab', 'Masalani', 'Modogashe'],
        'Wajir' => ['Wajir', 'Habaswein', 'Griftu', 'Bute', 'Eldas'],
        'Mandera' => ['Mandera', 'Elwak', 'Takaba', 'Rhamu', 'Banissa'],
        'Marsabit' => ['Marsabit', 'Moyale', 'Laisamis', 'North Horr', 'Sololo', 'Loiyangalani'],
        'Isiolo' => ['Isiolo', 'Merti', 'Garbatulla', 'Kinna'],
        'Meru' => ['Meru', 'Maua', 'Nkubu', 'Timau', 'Laare', 'Mikinduri', 'Kianjai'],
        'Tharaka-Nithi' => ['Chuka', 'Chogoria', 'Kathwana', 'Marimanti'],
        'Embu' => ['Embu', 'Runyenjes', 'Siakago', 'Kiritiri', 'Ishiara'],
        'Kitui' => ['Kitui', 'Mwingi', 'Mutomo', 'Kwa Vonza', 'Ikutha'],
        'Machakos' => ['Machakos', 'Athi River', 'Mlolongo', 'Syokimau', 'Kangundo', 'Tala', 'Matuu', 'Masii', 'Mwala', 'Kathiani'],
        'Makueni' => ['Wote', 'Emali', 'Sultan Hamud', 'Kibwezi', 'Makindu', 'Mtito Andei', 'Kikima', 'Nunguni', 'Tawa'],
        'Nyandarua' => ['Ol Kalou', 'Engineer', 'Njabini', 'Ol Joro Orok', 'Ndaragwa'],
        'Nyeri' => ['Nyeri', 'Karatina', 'Othaya', 'Mukurweini', 'Naro Moru', 'Chaka'],
        'Kirinyaga' => ['Kerugoya', 'Kutus', 'Sagana', 'Kagio', 'Wang\'uru', 'Kianyaga'],
        'Murang\'a' => ['Murang\'a', 'Kenol', 'Kangema', 'Kiriaini', 'Maragua', 'Makuyu', 'Kigumo', 'Kandara'],
        'Kiambu' => ['Kiambu', 'Thika', 'Ruiru', 'Juja', 'Kahawa Sukari', 'Ruaka', 'Kikuyu', 'Limuru', 'Githunguri', 'Gatundu', 'Karuri', 'Kimende'],
        'Turkana' => ['Lodwar', 'Kakuma', 'Lokichogio', 'Lokichar', 'Kalokol', 'Lokitaung'],
        'West Pokot' => ['Kapenguria', 'Makutano', 'Chepareria', 'Kacheliba', 'Ortum', 'Sigor'],
        'Samburu' => ['Maralal', 'Baragoi', 'Wamba', 'Archers Post'],
        'Trans Nzoia' => ['Kitale', 'Kiminini', 'Endebess', 'Kwanza'],
        'Uasin Gishu' => ['Eldoret', 'Burnt Forest', 'Turbo', 'Moi\'s Bridge', 'Ziwa', 'Kesses'],
        'Elgeyo-Marakwet' => ['Iten', 'Kapsowar', 'Tambach', 'Chepkorio', 'Kapcherop'],
        'Nandi' => ['Kapsabet', 'Nandi Hills', 'Mosoriot', 'Kobujoi', 'Kabiyet'],
        'Baringo' => ['Kabarnet', 'Eldama Ravine', 'Marigat', 'Mogotio', 'Chemolingot', 'Kabartonjo'],
        'Laikipia' => ['Nanyuki', 'Nyahururu', 'Rumuruti', 'Doldol'],
        'Nakuru' => ['Nakuru', 'Naivasha', 'Gilgil', 'Molo', 'Njoro', 'Subukia', 'Mai Mahiu', 'Elburgon', 'Salgaa'],
        'Narok' => ['Narok', 'Kilgoris', 'Ololulunga', 'Suswa'],
        'Kajiado' => ['Kajiado', 'Kitengela', 'Ngong', 'Ongata Rongai', 'Kiserian', 'Isinya', 'Namanga', 'Loitokitok'],
        'Kericho' => ['Kericho', 'Litein', 'Londiani', 'Kipkelion', 'Sosiot'],
        'Bomet' => ['Bomet', 'Sotik', 'Longisa', 'Silibwet', 'Ndanai'],
        'Kakamega' => ['Kakamega', 'Mumias', 'Malava', 'Butere', 'Khayega', 'Lumakanda', 'Navakholo'],
        'Vihiga' => ['Mbale', 'Chavakali', 'Luanda', 'Majengo', 'Hamisi', 'Kaimosi'],
        'Bungoma' => ['Bungoma', 'Webuye', 'Kimilili', 'Chwele', 'Malakisi', 'Kapsokwony', 'Bumula'],
        'Busia' => ['Busia', 'Malaba', 'Nambale', 'Port Victoria', 'Funyula', 'Butula'],
        'Siaya' => ['Siaya', 'Bondo', 'Ugunja', 'Yala', 'Usenge', 'Ukwala'],
        'Kisumu' => ['Kisumu', 'Ahero', 'Maseno', 'Muhoroni', 'Kombewa', 'Katito'],
        'Homa Bay' => ['Homa Bay', 'Mbita', 'Oyugis', 'Kendu Bay', 'Ndhiwa', 'Sindo'],
        'Migori' => ['Migori', 'Awendo', 'Rongo', 'Isebania', 'Kehancha', 'Uriri'],
        'Kisii' => ['Kisii', 'Ogembo', 'Suneka', 'Nyamache', 'Masimba', 'Marani'],
        'Nyamira' => ['Nyamira', 'Keroka', 'Nyansiongo', 'Ekerenyo'],
    ];

    /** The county of a town (any letter case), or null when it is not on the list. */
    public static function countyOf(string $town): ?string
    {
        foreach (self::BY_COUNTY as $county => $towns) {
            foreach ($towns as $t) {
                if (strcasecmp($t, $town) === 0) {
                    return $county;
                }
            }
        }
        return null;
    }

    /** The town as written on the list (any letter case in), or null. */
    public static function townName(string $town): ?string
    {
        foreach (self::BY_COUNTY as $towns) {
            foreach ($towns as $t) {
                if (strcasecmp($t, $town) === 0) {
                    return $t;
                }
            }
        }
        return null;
    }

    /**
     * Whether a fee the owner writes for [$county] covers all its towns: the cities (Nairobi, Mombasa), and counties whose
     * name is not also a town (Makueni, Uasin Gishu ...). "Nakuru" or "Kisumu" is the town only: Naivasha is not Nakuru town.
     */
    public static function countyWide(string $county): bool
    {
        if (in_array($county, self::CITY_COUNTIES, true)) {
            return true;
        }
        return isset(self::BY_COUNTY[$county]) && self::townName($county) === null;
    }

    /** The counties whose fee covers all their towns (for the shop page). @return list<string> */
    public static function countyWideList(): array
    {
        return array_values(array_filter(array_keys(self::BY_COUNTY), [self::class, 'countyWide']));
    }
}
