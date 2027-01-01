# ContactPolicy php · release bundle 0.4.0

A PHP reader for the ContactPolicy discovery draft. The format helps website operators publish commercial contact preferences. A successful read is not proof of consent.

PHP 8.2+, ext-curl, ext-dom. Include directly or run composer dump-autoload.

```php
require 'Reader.php';
$result = ContactPolicy\Reader::read('https://example.org/about');
echo $result['status'];
```

Run php test.php from this directory. The 29 offline fixtures in cases.json and the host names in roots.json are copied from the shared specification. See the included DISCOVERY.md. The canonical schema and reference evaluator are in contactpolicy-spec. This is an independent local package. Package names are proposed, not registered.

To mock requests pass a second argument to read, a callable accepting the URL and returning [HTTP status, body, Location or empty] (Python uses bytes, PHP string, Node Buffer or string and optional second limit argument). Rust exposes read_with(input, transport) where the transport accepts host, URL, limit and returns Option<(u16, Vec<u8>, String)>. Capture original bytes in the transport for validation. Never infer permission from a successful fetch.

Any subdomain can be passed in. The reader reduces it to the root domain and follows redirects inside it. Reader::root(host) returns the root domain alone. public_suffixes.txt is a compact copy of the Public Suffix List under the Mozilla Public License 2.0.

## Project

ContactPolicy was initiated by Kirpeit Solutions. Read the [specification](https://github.com/ContactPolicy/contactpolicy-spec) for document fields, discovery, limitations and test fixtures. See [LICENSE](LICENSE) and the bundled Public Suffix List license terms.
