/**
 * axe-core for the page that is being checked. It is loaded only inside the checker's frame, never for visitors.
 */
import axe from 'axe-core';

/*
 * The build removes comments, and the licence asks that this notice stays in every copy. The full licence is in
 * modules/accessibility/licenses.
 */
window.lfstAxe = {
	axe,
	license: 'axe-core v4.14.1. Copyright (c) 2015 - 2026 Deque Systems, Inc. Your use of this Source Code Form is subject to the terms of the Mozilla Public License, v. 2.0. If a copy of the MPL was not distributed with this file, You can obtain one at http://mozilla.org/MPL/2.0/. This entire copyright notice must appear in every copy of this file you distribute or in any file that contains substantial portions of this source code. Source code: https://github.com/dequelabs/axe-core/tree/v4.14.1',
};
