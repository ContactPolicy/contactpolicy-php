<?php
declare(strict_types=1);
namespace ContactPolicy;

/** Discovery only. Does not establish consent or validate policy semantics. */
final class Reader
{
    private const LABEL = "[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?";

    /** Registrable domain: www.shop.example.co.jp => example.co.jp. A public suffix itself is returned unchanged. */
    public static function root(string $host): string
    {
        static $list = null;
        $list ??= file_get_contents(__DIR__ . "/public_suffixes.txt");
        $has = static fn($rule) => str_contains($list, "\n$rule\n");
        $labels = explode(".", strtolower($host));
        $n = count($labels);
        $size = 1;
        for ($i = 0; $i < $n; $i++) {
            $name = implode(".", array_slice($labels, $i));
            $parent = implode(".", array_slice($labels, $i + 1));
            if ($has("!" . $name)) {
                $size = $n - $i - 1;
                break;
            }
            if ($has($name) || ($parent !== "" && $has("*." . $parent))) {
                $size = $n - $i;
                break;
            }
        }
        return implode(".", array_slice($labels, -min($n, $size + 1)));
    }

    public static function read(string $input, ?callable $fetch = null): array
    {
        if (
            !preg_match(
                '~^(?:https?://)?((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})(?:/[^\s]*)?$~iD',
                trim($input),
                $m,
            ) ||
            strlen($m[1]) > 253
        ) {
            throw new \InvalidArgumentException("Invalid domain");
        }
        $host = self::root($m[1]);
        $under = "https://(?:" . self::LABEL . "\\.)*" . preg_quote($host, "~");
        $origin = "https://$host";
        $root = "$origin/contactpolicy.json";
        $trace = [];
        // Follows up to three redirects inside the root domain, always with HTTPS.
        $get = static function ($url, $limit) use (&$trace, $fetch, $under) {
            for ($hop = 0; ; $hop++) {
                try {
                    $r = $fetch ? $fetch($url) : self::https($url, $limit);
                    [$code, $body, $to] = [$r[0], $r[1], $r[2] ?? ""];
                    if (strlen($body) > $limit) {
                        [$code, $body] = [0, ""];
                    }
                } catch (\Throwable $e) {
                    [$code, $body, $to] = [0, "", ""];
                }
                $trace[] = [
                    "url" => $url,
                    "code" => $code,
                    "observed_at" => time(),
                    "sha256" => $code ? hash("sha256", $body) : null,
                ];
                $to = preg_match("~^/(?!/)~", $to)
                    ? self::origin($url) . $to
                    : preg_replace("~^http://~", "https://", $to);
                if (
                    $hop === 3 ||
                    !in_array($code, [301, 302, 303, 307, 308], true) ||
                    !preg_match("~^$under(?:/[^\\s#]*)?$~D", $to)
                ) {
                    return [$code, $body, $url];
                }
                $url = $to;
            }
        };
        $is_json = static fn($url) => str_ends_with(strtok($url, "?"), ".json");
        $finish = static function ($status, $policy = null, $link = null) use (
            &$trace,
        ) {
            return compact("status", "policy", "link", "trace") + [
                "legal_consent" => "not_assessed",
            ];
        };
        $decode = static function ($body, $link) use ($finish, $host) {
            $p = json_decode($body, false, 64);
            if (
                !is_object($p) ||
                ($p->domain ?? null) !== $host ||
                !isset($p->version) ||
                !is_object($p->channels ?? null)
            ) {
                return $finish("invalid_document", null, $link);
            }
            return $finish(
                $p->version === "0.1"
                    ? "found_unvalidated"
                    : "unsupported_version",
                $p,
                $link,
            );
        };
        [$rc, $body, $at] = $get($root, 65536);
        if ($rc === 200 && $is_json($at)) {
            return $decode($body, $at === $root ? null : $at);
        }
        if ($rc === 200) {
            $rc = 404; // The server forwards every path to a page.
        }
        [$hc, $html, $home] = $get("$origin/", 1048576);
        if ($hc !== 200) {
            return $finish("unavailable");
        }
        $links = [];
        if (trim($html) !== "") {
            $dom = new \DOMDocument();
            @$dom->loadHTML(
                $html,
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
            );
            foreach ((new \DOMXPath($dom))->query("/html/head/meta") as $node) {
                if (
                    strtolower(trim($node->getAttribute("name"))) !==
                    "contact-policy"
                ) {
                    continue;
                }
                $v = trim($node->getAttribute("content"));
                $links[] = str_starts_with($v, "/") ? self::origin($home) . $v : $v;
            }
        }
        $links = array_unique($links);
        if (!$links) {
            return $finish(
                in_array($rc, [404, 410], true) ? "not_found" : "unavailable",
            );
        }
        if (count($links) > 1) {
            return $finish("conflict");
        }
        $url = $links[0];
        if (
            !preg_match(
                "~^$under" .
                    '/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.json$~D',
                $url,
            )
        ) {
            return $finish("invalid_link");
        }
        if (in_array($url, array_column($trace, "url"), true)) {
            return $finish("linked_unavailable", null, $url);
        }
        [$code, $body, $at] = $get($url, 65536);
        return $code === 200 && $is_json($at)
            ? $decode($body, $url)
            : $finish("linked_unavailable", null, $url);
    }

    private static function origin(string $url): string
    {
        return "https://" . parse_url($url, PHP_URL_HOST);
    }

    private static function https(string $url, int $limit): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        if (
            !filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE,
            )
        ) {
            return [0, ""];
        }
        $ch = curl_init($url);
        $data = "";
        curl_setopt_array($ch, [
            CURLOPT_PROXY => "",
            CURLOPT_RESOLVE => ["$host:443:$ip"],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => "ContactPolicy/0.2",
            CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (
                &$data,
                $limit,
            ) {
                if (strlen($data) + strlen($chunk) > $limit) {
                    return 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            },
        ]);
        return curl_exec($ch)
            ? [
                curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                $data,
                (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL),
            ]
            : [0, ""];
    }
}
