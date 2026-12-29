<?php

return [
    'subject' => ':app: advice comes from templates instead of GigaChat',
    'heading' => 'Over half of the advice in the last day came from templates',
    'intro' => 'GigaChat did not answer or returned unusable text, so the service used template advice. Users still get advice, but without text from the model.',
    'templates' => 'Template advice',
    'of' => 'of',
    'period' => 'Period',
    'causes' => 'Possible causes: GIGACHAT_CLIENT_ID and GIGACHAT_CLIENT_SECRET expired or are wrong, a TLS error, the request limit (429), the API is down or timed out, the API address changed (GIGACHAT_BASE_URL), the response format changed. The cause of each fallback is logged in a line with the word GigaChat.',
    'next_step' => 'Check the log and the statistics on the server:',
];
