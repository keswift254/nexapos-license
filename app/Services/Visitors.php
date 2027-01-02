<?php

declare(strict_types=1);

namespace License\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Website visitors (owner, 2027-01-02): how many people opened nexapos.cc, the shop, the web POS and the Lite till,
 * for the admin dashboard's Website visitors card. billing.nexapos.cc is not counted here (its code is a separate
 * project): its figures come from the hosting's own daily stats (AWStats), read as they are.
 *
 * Counted the way Plausible does it, with no cookies and nothing kept about a person: each page sends one small
 * beacon (nexapos.cc/visit.js), and a visitor is a keyed hash of the site, the connection address and the browser's
 * user agent under a salt made for that day (Africa/Nairobi). Salts and hashes are deleted as soon as the day is over,
 * so a person cannot be followed from one day to the next, and no address or user agent is ever written anywhere.
 * What stays is one row per site per day: how many people, how many pages.
 *
 * Consequences, said on the card: one person is counted once per day per site, so "7 days" adds up the days (someone
 * who came on 3 days counts 3 times); people sharing one mobile-network address with the same phone and browser count
 * once. Robots (by user agent), other sites (by Origin) and floods are not counted: at most MAX_VISITORS_PER_ADDRESS
 * new people per address per site per day (kept loose: carrier NAT puts many real phones behind one address) and
 * MAX_PAGES_PER_VISITOR pages per person per day.
 */
final class Visitors
{
    public const SITES = ['website', 'shop', 'pos', 'lite'];
    public const DAYS = 30;
    private const ORIGINS = ['https://nexapos.cc', 'https://www.nexapos.cc'];
    private const ROBOTS = '/bot|crawl|spider|slurp|scrap|preview|headless|lighthouse|pagespeed|gtmetrix|curl|wget|python|java\/|'
        . 'httpclient|okhttp|go-http|axios|node-fetch|undici|facebookexternalhit|whatsapp|telegram|discord|skype|slack|'
        . 'monitor|uptime|pingdom|phantom|selenium|puppeteer|playwright/i';
    private const MAX_VISITORS_PER_ADDRESS = 300;
    private const MAX_PAGES_PER_VISITOR = 200;
    private const ZONE = 'Africa/Nairobi';

    private PDO $pdo;
    private string $awstatsDir;
    private ?DateTimeImmutable $now;
    private int $maxVisitorsPerAddress;
    private int $maxPagesPerVisitor;

    /** $awstatsDir: the website's AWStats folder (billing's is its billing/ folder). $now: tests only. */
    public function __construct(PDO $pdo, ?string $awstatsDir = null, ?DateTimeImmutable $now = null)
    {
        $this->pdo = $pdo;
        $env = getenv('LICENSE_AWSTATS_DIR');
        // On the hosting: /home/<user>/domains/license.nexapos.cc/app/Services -> /home/<user>/domains/nexapos.cc/awstats
        $this->awstatsDir = rtrim($awstatsDir ?? ($env !== false && $env !== '' ? $env : dirname(__DIR__, 3) . '/nexapos.cc/awstats'), '/');
        $this->now = $now;
        // Lower limits for the tests only (tests/visitors/run.sh); never set on the hosting.
        $visitors = getenv('LICENSE_VISITORS_PER_ADDRESS');
        $this->maxVisitorsPerAddress = $visitors !== false && (int) $visitors > 0 ? (int) $visitors : self::MAX_VISITORS_PER_ADDRESS;
        $pages = getenv('LICENSE_VISITOR_PAGES');
        $this->maxPagesPerVisitor = $pages !== false && (int) $pages > 0 ? (int) $pages : self::MAX_PAGES_PER_VISITOR;
        self::ensureSchema($pdo);
    }

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS site_visit_days (
            day DATE NOT NULL,
            site VARCHAR(16) NOT NULL,
            visitors INT UNSIGNED NOT NULL DEFAULT 0,
            pageviews INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (day, site)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS site_visit_seen (
            day DATE NOT NULL,
            site VARCHAR(16) NOT NULL,
            visitor CHAR(32) NOT NULL,
            address CHAR(32) NOT NULL,
            pageviews INT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (day, site, visitor),
            KEY site_visit_seen_address (day, site, address)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS site_visit_salts (
            day DATE NOT NULL PRIMARY KEY,
            salt CHAR(64) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    private function now(): DateTimeImmutable
    {
        return ($this->now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(self::ZONE));
    }

    /** The Origin of the beacon, or the scheme and host of its Referer when a browser sent no Origin. */
    public static function originOf(string $origin, string $referer): string
    {
        $origin = trim($origin);
        if ($origin !== '' && $origin !== 'null') {
            return rtrim(strtolower($origin), '/');
        }
        $parts = parse_url(trim($referer));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        return strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    }

    /** One page opened. True when it was counted (tests); the beacon's answer is always 204 either way. */
    public function record(string $site, string $origin, string $address, string $agent): bool
    {
        $agent = mb_substr(trim($agent), 0, 400);
        $address = trim($address);
        if (!in_array($site, self::SITES, true) || !in_array($origin, self::ORIGINS, true)
            || $address === '' || $agent === '' || preg_match(self::ROBOTS, $agent) === 1) {
            return false;
        }
        $day = $this->now()->format('Y-m-d');
        $salt = $this->salt($day);
        $visitor = substr(hash_hmac('sha256', $site . "\n" . $address . "\n" . $agent, $salt), 0, 32);
        $addressKey = substr(hash_hmac('sha256', $site . "\n" . $address, $salt), 0, 32);

        $seen = $this->pdo->prepare('SELECT pageviews FROM site_visit_seen WHERE day = ? AND site = ? AND visitor = ?');
        $seen->execute([$day, $site, $visitor]);
        $pages = $seen->fetchColumn();
        if ($pages !== false) {
            if ((int) $pages >= $this->maxPagesPerVisitor) {
                return false;
            }
            $this->pdo->prepare('UPDATE site_visit_seen SET pageviews = pageviews + 1 WHERE day = ? AND site = ? AND visitor = ?')
                ->execute([$day, $site, $visitor]);
            $this->pdo->prepare('UPDATE site_visit_days SET pageviews = pageviews + 1 WHERE day = ? AND site = ?')->execute([$day, $site]);
            return true;
        }
        $fromAddress = $this->pdo->prepare('SELECT COUNT(*) FROM site_visit_seen WHERE day = ? AND site = ? AND address = ?');
        $fromAddress->execute([$day, $site, $addressKey]);
        if ((int) $fromAddress->fetchColumn() >= $this->maxVisitorsPerAddress) {
            return false;
        }
        $insert = $this->pdo->prepare('INSERT IGNORE INTO site_visit_seen (day, site, visitor, address) VALUES (?, ?, ?, ?)');
        $insert->execute([$day, $site, $visitor, $addressKey]);
        $isNew = $insert->rowCount() === 1;
        $this->pdo->prepare('INSERT INTO site_visit_days (day, site, visitors, pageviews) VALUES (?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE visitors = visitors + VALUES(visitors), pageviews = pageviews + 1')
            ->execute([$day, $site, $isNew ? 1 : 0]);
        return true;
    }

    /** The day's salt, made by the first visit of the day; the one that makes it also deletes every earlier day's. */
    private function salt(string $day): string
    {
        $insert = $this->pdo->prepare('INSERT IGNORE INTO site_visit_salts (day, salt) VALUES (?, ?)');
        $insert->execute([$day, bin2hex(random_bytes(32))]);
        if ($insert->rowCount() === 1) {
            $this->pdo->prepare('DELETE FROM site_visit_salts WHERE day < ?')->execute([$day]);
            $this->pdo->prepare('DELETE FROM site_visit_seen WHERE day < ?')->execute([$day]);
        }
        $select = $this->pdo->prepare('SELECT salt FROM site_visit_salts WHERE day = ?');
        $select->execute([$day]);
        return (string) $select->fetchColumn();
    }

    /** What the dashboard shows: each counted site's last 30 days (and the 30 before, for the change), plus AWStats. */
    public function summary(): array
    {
        $today = $this->now()->setTime(0, 0);
        $from = $today->modify('-' . (2 * self::DAYS - 1) . ' days')->format('Y-m-d');
        $rows = $this->pdo->prepare('SELECT day, site, visitors, pageviews FROM site_visit_days WHERE day >= ? ORDER BY day');
        $rows->execute([$from]);
        $byDay = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byDay[(string) $row['site']][(string) $row['day']] = [(int) $row['visitors'], (int) $row['pageviews']];
        }
        $started = $this->pdo->query('SELECT MIN(day) FROM site_visit_days')->fetchColumn();
        $sites = [];
        foreach (self::SITES as $site) {
            $series = [];
            $previous = 0;
            for ($i = 2 * self::DAYS - 1; $i >= 0; $i--) {
                $day = $today->modify('-' . $i . ' days')->format('Y-m-d');
                [$visitors, $pages] = $byDay[$site][$day] ?? [0, 0];
                if ($i >= self::DAYS) {
                    $previous += $visitors;
                } else {
                    $series[] = ['day' => $day, 'visitors' => $visitors, 'pageviews' => $pages];
                }
            }
            $sites[$site] = ['days' => $series, 'previous_30' => $previous];
        }
        return [
            'today' => $today->format('Y-m-d'),
            'timezone' => self::ZONE,
            'counting_since' => $started === false || $started === null ? null : (string) $started,
            'sites' => $sites,
            'host' => [
                'website' => $this->awstats($this->awstatsDir . '/.data', 'nexapos.cc'),
                'billing' => $this->awstats($this->awstatsDir . '/billing/.data', 'billing.nexapos.cc'),
            ],
        ];
    }

    /**
     * AWStats' figures for one domain, from this month's and last month's data files: visits per day for the last 30
     * days it has (it is updated about once a day, so today is usually missing), unique visitors this month and last,
     * and when it last updated. ['available' => false] when the files cannot be read.
     */
    public function awstats(string $dataDir, string $domain): array
    {
        $month = $this->now()->modify('first day of this month');
        $files = [];
        foreach ([$month->modify('-1 month'), $month] as $m) {
            $path = $dataDir . '/awstats' . $m->format('mY') . '.' . $domain . '.txt';
            $text = @is_readable($path) ? @file_get_contents($path, false, null, 0, 4 * 1024 * 1024) : false;
            $files[$m->format('Y-m')] = is_string($text) ? $text : null;
        }
        $current = $files[$month->format('Y-m')];
        $previous = $files[$month->modify('-1 month')->format('Y-m')];
        if ($current === null && $previous === null) {
            return ['available' => false];
        }
        $visits = [];
        foreach ([$previous, $current] as $text) {
            foreach (self::awstatsSection((string) $text, 'DAY') as $line) {
                $cols = preg_split('/\s+/', trim($line));
                if (count($cols) >= 5 && preg_match('/^\d{8}$/', $cols[0]) === 1) {
                    $day = substr($cols[0], 0, 4) . '-' . substr($cols[0], 4, 2) . '-' . substr($cols[0], 6, 2);
                    $visits[$day] = ['visits' => (int) $cols[4], 'pageviews' => (int) $cols[1]];
                }
            }
        }
        $today = $this->now()->setTime(0, 0);
        $series = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $day = $today->modify('-' . $i . ' days')->format('Y-m-d');
            $series[] = ['day' => $day] + ($visits[$day] ?? ['visits' => 0, 'pageviews' => 0]);
        }
        $updated = null;
        foreach ([$current, $previous] as $text) {
            $stamp = self::awstatsGeneral((string) $text, 'LastUpdate');
            if ($stamp !== null && preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})/', $stamp, $m) === 1) {
                $updated = "$m[1]-$m[2]-$m[3] $m[4]:$m[5]";
                break;
            }
        }
        $unique = fn (?string $text): ?int => $text === null ? null : (int) (self::awstatsGeneral($text, 'TotalUnique') ?? 0);
        return [
            'available' => true,
            'updated' => $updated,
            'days' => $series,
            'unique_this_month' => $unique($current),
            'unique_last_month' => $unique($previous),
        ];
    }

    /** @return string[] the lines between BEGIN_<name> and END_<name> */
    private static function awstatsSection(string $text, string $name): array
    {
        if (preg_match('/^BEGIN_' . $name . ' \d+\r?\n(.*?)^END_' . $name . '\b/ms', $text, $m) !== 1) {
            return [];
        }
        return preg_split('/\r?\n/', trim($m[1])) ?: [];
    }

    private static function awstatsGeneral(string $text, string $key): ?string
    {
        foreach (self::awstatsSection($text, 'GENERAL') as $line) {
            $cols = preg_split('/\s+/', trim($line));
            if (($cols[0] ?? '') === $key && isset($cols[1])) {
                return $cols[1];
            }
        }
        return null;
    }
}
