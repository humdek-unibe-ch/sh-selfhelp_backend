<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

/**
 * A stored file a service has decided to hand to a client, as plain values: where it is, the name to offer it
 * under, its content type and whether it is shown inline or only downloaded (rule 1.4b: a service decides, the
 * controller draws). The controller turns it into a response ({@see \App\Http\FileResponse}); the bytes and the
 * headers are the same as before the services stopped building responses.
 */
final class DeliveredFile
{
    /** Shown in the browser (the value of the `Content-Disposition` type). */
    public const DISPOSITION_INLINE = 'inline';

    /** Only downloaded (the value of the `Content-Disposition` type). */
    public const DISPOSITION_ATTACHMENT = 'attachment';

    /**
     * @param string $disposition {@see DISPOSITION_INLINE} or {@see DISPOSITION_ATTACHMENT}
     * @param string|null $contentType the type the disposition was chosen on, null when it cannot be told; the
     *                                 response derives its own `Content-Type` from the file
     */
    public function __construct(
        public readonly string $absolutePath,
        public readonly string $name,
        public readonly ?string $contentType,
        public readonly string $disposition,
    ) {
    }
}
