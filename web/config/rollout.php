<?php
// Only trusted, dedicated TCP echo proxies may be used for automatic acceptance.
// Key = managed node ID. Value = ['name' => 'my-echo', 'port' => 26001].
// Use the registered server address. No probe target can be supplied over HTTP.
return ['probes' => []];
