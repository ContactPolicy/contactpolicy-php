<?php
require __DIR__ . "/Reader.php";
$load = fn($f) => json_decode(file_get_contents(__DIR__ . "/$f.json"), true);
foreach ($load("roots") as $host => $root) {
    if (ContactPolicy\Reader::root($host) !== $root) {
        throw new Exception("root $host");
    }
}
foreach ($load("cases") as $i => $case) {
    $r = ContactPolicy\Reader::read(
        $case["input"] ?? "https://EXAMPLE.org/hello",
        fn($url) => $case["pages"][$url],
    );
    if (
        $r["status"] !== $case["status"] ||
        array_column($r["trace"], "url") !==
            ($case["trace"] ?? array_keys($case["pages"])) ||
        $r["legal_consent"] !== "not_assessed"
    ) {
        throw new Exception("case $i " . $r["status"]);
    }
}
echo "PHP OK\n";
