<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        /* Tailwind CSS-like styles */
        .max-w-800 {
            max-width: 800px;
        }

        .mx-auto {
            margin-left: auto;
            margin-right: auto;
        }

        .p-20 {
            padding: 20px;
        }

        .bg-gray-100 {
            background-color: #f8f9fa;
        }

        .border {
            border-width: 1px;
            border-style: solid;
            border-color: #dee2e6;
        }

        .rounded {
            border-radius: 0.25rem;
        }

        .mb-4 {
            margin-bottom: 1rem;
        }

        .flex {
            display: flex;
        }

        .justify-between {
            justify-content: space-between;
        }

        .items-center {
            align-items: center;
        }

        .border-b {
            border-bottom: 1px solid #dee2e6;
        }

        .last:border-b-0:last-child {
            border-bottom: none;
        }

        .text-blue-600 {
            color: #0066cc;
        }

        .font-medium {
            font-weight: 500;
        }

        .hover\:underline:hover {
            text-decoration: underline;
        }

        .text-gray-600 {
            color: #6c757d;
        }

        .text-sm {
            font-size: 0.875rem;
        }

        .mt-1 {
            margin-top: 0.25rem;
        }

        .md\:p-10 {
            padding: 10px;
        }

        @media (max-width: 600px) {
            .flex-col {
                flex-direction: column;
            }

            .items-start {
                align-items: flex-start;
            }
        }
    </style>
</head>

<body class="font-sans leading-6 text-gray-800 max-w-800 mx-auto p-20">
    <div class="email-content">
        {!! $body !!}
    </div>

    {{-- The attachment block is rendered only for mails that pass a `files` list:
         the others carry no document and must not say "no attached document". --}}
    @if(!isset($files))
    @elseif(count($files) > 0)
    <div class="file-list bg-gray-100 border rounded p-4 mb-4">
        <h3 class="font-medium text-lg mb-2">{{ trans('email.attached_documents', [], $locale ?? app()->getLocale()) }}</h3>
        @foreach($files as $file)
        <div class="file-item flex justify-between items-center border-b last:border-b-0 py-2">
            <div>
                <span class="file-name text-blue-600 font-medium">
                    📄 {{ $file['file_name'] }}
                </span>
            </div>
            <span class="file-size text-gray-600 text-sm ml-2">
                ({{ $file['size'] }} KB)
            </span>
        </div>
        @endforeach
    </div>
    @else
    <p>{{ trans('email.no_attached_documents', [], $locale ?? app()->getLocale()) }}</p>
    @endif

</body>

</html>