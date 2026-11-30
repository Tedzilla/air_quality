<?php

// Router for a fake EEA download API, used by the ingest resilience tests.
// FAKE_EEA_MODE=error   -> HTTP 500
// FAKE_EEA_MODE=garbage -> HTTP 200 with a body that is not a zip file
// FAKE_EEA_MODE=zip     -> HTTP 200 with the zip file at FAKE_EEA_ZIP, for every request

declare(strict_types=1);

$mode = getenv('FAKE_EEA_MODE') ?: 'error';

if ($mode === 'zip') {
    header('Content-Type: application/zip');
    readfile((string) getenv('FAKE_EEA_ZIP'));
    return true;
}

if ($mode === 'garbage') {
    header('Content-Type: application/zip');
    echo str_repeat('<html>maintenance</html>', 10);
    return true;
}

http_response_code(500);
echo 'Internal Server Error';
return true;
