/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

import DocumentService from '@typo3/core/document-service.js';

// The attribute "autofocus" has no effect in the backend frame
DocumentService.ready().then(() => {
  document.querySelector('[data-nr-be-email-confirm-focus]')?.focus();
});
