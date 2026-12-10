{{-- Swagger UI. Asetnya dimuat dari CDN dengan versi tetap. --}}
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>contribo API — Swagger</title>
    <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5.36.0/swagger-ui.css">
</head>
<body>
    <p style="font-family: sans-serif; margin: 12px 20px">
        Endpoint yang butuh login: <a href="/auth/github/redirect">masuk dengan GitHub</a>, lalu buka lagi halaman ini.
    </p>
    <div id="swagger"></div>

    <script src="https://unpkg.com/swagger-ui-dist@5.36.0/swagger-ui-bundle.js" crossorigin></script>
    <script>
        @verbatim
        const cookie = (name) => document.cookie.split('; ').find((c) => c.startsWith(name + '='))?.slice(name.length + 1);

        // Cookie CSRF harus ada sebelum request yang mengubah data.
        fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).then(() => {
            const ui = SwaggerUIBundle({
                url: '/docs/openapi.yaml',
                dom_id: '#swagger',
                deepLinking: true,
                docExpansion: 'list',
                tryItOutEnabled: true,
                // "Try it out" harus menuju server tempat halaman ini dibuka.
                onComplete: () => ui.oas3Actions.setSelectedServer(window.location.origin),
                requestInterceptor: (request) => {
                    const token = cookie('XSRF-TOKEN');
                    if (token) {
                        request.headers['X-XSRF-TOKEN'] = decodeURIComponent(token);
                    }
                    request.headers['Accept'] = 'application/json';
                    if (request.headers['X-GitHub-Delivery'] === '{{$guid}}') {
                        request.headers['X-GitHub-Delivery'] = crypto.randomUUID();
                    }
                    return request;
                },
            });
        });
        @endverbatim
    </script>
</body>
</html>
