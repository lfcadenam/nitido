<!DOCTYPE html>
<html lang="es" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'NÍTIDO | Lavado y Desinfección de Cascos')</title>
    <meta name="description" content="Reserva en línea el lavado integral y desinfección a vapor de tu casco en NÍTIDO. Sé imparable, con tu casco como nuevo.">

    <!-- Favicons NÍTIDO -->
    <link rel="icon" type="image/jpeg" href="/assets/brand/logo-nitido-dark.jpg">
    <link rel="apple-touch-icon" href="/assets/brand/logo-nitido-dark.jpg">

    <!-- Plus Jakarta Sans — tipografía unificada NÍTIDO -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Tailwind CSS CDN -->
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        nitido: {
                            dark:    '#0f172a',
                            primary: '#0284c7',
                            hover:   '#0369a1',
                            cyan:    '#06b6d4',
                            soft:    '#f0f9ff',
                            surface: '#f8fafc',
                            border:  '#e2e8f0',
                        }
                    }
                }
            }
        }
    </script>
    <!-- Alpine.js CDN -->
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <!-- Lucide Icons CDN -->
    <script src="https://unpkg.com/lucide@latest"></script>

    <style>
        [x-cloak] { display: none !important; }
        * { font-family: 'Plus Jakarta Sans', system-ui, sans-serif; }

        .nitido-glass {
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
        }

        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #f8fafc; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 99px; }

        .no-scrollbar::-webkit-scrollbar { display: none !important; width: 0 !important; height: 0 !important; }
        .no-scrollbar { -ms-overflow-style: none !important; scrollbar-width: none !important; }
    </style>
</head>
<body class="bg-[#f8fafc] text-[#0f172a] antialiased min-h-screen flex flex-col selection:bg-[#0284c7] selection:text-white">

    <!-- ===== NAVBAR NÍTIDO ===== -->
    <header class="sticky top-0 z-50 nitido-glass border-b border-slate-200/80 shadow-xs">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 h-16 sm:h-20 flex items-center justify-between gap-3">

            <!-- Identidad NÍTIDO -->
            <a href="{{ url('/') }}" class="flex items-center gap-3 group min-w-0">
                <img src="/assets/brand/logo-nitido-dark.jpg"
                     alt="NÍTIDO"
                     class="h-10 w-10 sm:h-11 sm:w-11 rounded-2xl object-cover shrink-0 shadow-sm border border-slate-200 transition-transform group-hover:scale-[1.03]">
                <div class="min-w-0">
                    <span class="font-extrabold text-sm sm:text-base tracking-tight text-slate-900 block leading-none">NÍTIDO</span>
                    <p class="text-[10px] text-[#0284c7] font-bold tracking-widest uppercase mt-1 truncate">Lavado y Desinfección de Cascos</p>
                </div>
            </a>

            <!-- Acciones de navbar -->
            <div class="flex items-center gap-2 shrink-0">
                <a href="{{ url('/') }}"
                   class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-xs font-semibold
                          text-slate-700 bg-white hover:bg-sky-50 hover:text-[#0284c7]
                          border border-slate-200 transition-colors shadow-2xs">
                    <i data-lucide="calendar-plus" class="w-3.5 h-3.5 shrink-0 text-slate-400"></i>
                    <span class="hidden sm:inline">Nueva Reserva</span>
                </a>
                <a href="{{ url('/reserva/consulta') }}"
                   class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-full text-xs font-semibold
                          text-slate-700 bg-white hover:bg-sky-50 hover:text-[#0284c7]
                          border border-slate-200 transition-colors shadow-2xs">
                    <i data-lucide="search" class="w-3.5 h-3.5 shrink-0 text-slate-400"></i>
                    <span class="hidden sm:inline">Consultar Reserva</span>
                </a>
            </div>
        </div>
    </header>

    <!-- ===== CONTENIDO PRINCIPAL ===== -->
    <main class="flex-grow">
        @yield('content')
    </main>

    <!-- ===== FOOTER NÍTIDO ===== -->
    <footer class="bg-white border-t border-slate-200/80 mt-16">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 py-8">
            <div class="flex flex-col sm:flex-row items-center sm:items-start justify-between gap-4 sm:gap-8">
                <div class="flex items-center gap-3 shrink-0">
                    <img src="/assets/brand/logo-nitido-dark.jpg"
                         alt="NÍTIDO"
                         class="w-10 h-10 rounded-xl object-cover shadow-xs border border-slate-200">
                    <div>
                        <p class="font-extrabold text-sm text-slate-900">NÍTIDO</p>
                        <p class="text-[11px] text-slate-500">Lavado y Desinfección de Cascos · Bogotá, Colombia</p>
                    </div>
                </div>
                <div class="text-center sm:text-right">
                    <p class="text-[11px] text-slate-700 font-semibold">Sé imparable, con tu casco como nuevo.</p>
                    <p class="text-[11px] text-slate-400 mt-0.5">Recogida a partir de las 5:00 PM &nbsp;|&nbsp; Lunes a Sábado &nbsp;|&nbsp; WhatsApp 310 608 0402</p>
                </div>
            </div>

            <div class="mt-6 pt-5 border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-2 text-[10px] text-slate-400">
                <span>Desarme completo · Lavado profundo · Desinfección a vapor</span>
                <span>
                    Desarrollado por
                    <span class="font-bold text-slate-600">Nuvex Tecnología</span>
                    &copy; {{ date('Y') }}
                </span>
            </div>
        </div>
    </footer>

    @unless(View::hasSection('hide_floating_whatsapp'))
        @php
            $portalWaPhone = isset($appointment) && $appointment->tenant?->whatsapp_number
                ? preg_replace('/\D/', '', $appointment->tenant->whatsapp_number)
                : (isset($tenant) && $tenant->whatsapp_number ? preg_replace('/\D/', '', $tenant->whatsapp_number) : '573106080402');
            if (strlen($portalWaPhone) === 10 && str_starts_with($portalWaPhone, '3')) {
                $portalWaPhone = '57' . $portalWaPhone;
            }
        @endphp

        <a href="https://wa.me/{{ $portalWaPhone }}?text=Hola%20N%C3%8DTIDO%2C%20quisiera%20consultar%20sobre%20el%20lavado%20de%20cascos"
           target="_blank"
           rel="noopener noreferrer"
           aria-label="Contactar por WhatsApp a NÍTIDO"
           title="Chatea con NÍTIDO por WhatsApp"
           class="fixed bottom-6 right-6 z-50 group flex items-center gap-2.5 bg-[#25D366] hover:bg-[#20BD5A] text-white px-4 py-3 rounded-full shadow-[0_8px_24px_rgba(37,211,102,0.30)] hover:shadow-[0_12px_28px_rgba(37,211,102,0.40)] transition-all duration-200 hover:scale-[1.04] active:scale-[0.98]">
            <svg class="w-5 h-5 shrink-0 fill-current" viewBox="0 0 24 24">
                <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.711 2.598 2.669-.699c.969.542 1.897.82 2.791.82h.001c3.181 0 5.768-2.586 5.768-5.766 0-3.18-2.587-5.766-5.769-5.766zm3.376 8.204c-.149.419-.747.781-1.026.832-.27.05-.62.072-1.808-.419-1.52-.628-2.502-2.18-2.578-2.282-.075-.102-.614-.817-.614-1.558 0-.741.388-1.106.526-1.255.138-.149.3-.186.4-.186.1 0 .2.001.288.006.094.005.218-.035.341.262.126.305.433 1.056.471 1.134.038.077.063.168.013.268-.05.101-.075.163-.15.251-.075.088-.158.197-.225.264-.075.075-.153.156-.066.305.087.149.387.639.83 1.033.57.507 1.051.664 1.2.739.149.075.237.063.325-.038.088-.101.376-.438.476-.588.1-.15.2-.125.338-.075.138.05.877.413 1.027.488.15.075.25.112.288.175.037.063.037.363-.112.782z"/>
            </svg>
            <span class="text-xs font-bold tracking-wide">WhatsApp</span>
        </a>
    @endunless

    <script>lucide.createIcons();</script>
    @stack('scripts')
</body>
</html>
