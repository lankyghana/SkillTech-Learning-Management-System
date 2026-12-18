import '@testing-library/jest-dom'

import { configure } from '@testing-library/react'

// The suite runs many files in parallel. On a busy machine a page can take longer than the 1000 ms default
// to render, so findBy and waitFor give a page 5 s before they fail. A passing test is not slower: they
// return as soon as the condition holds. (UserManagement's "asks the server for another page" was the case.)
configure({ asyncUtilTimeout: 5000 })

// ProseMirror (the rich-text editor) measures text while it edits. jsdom does no layout, so these
// measuring calls do not exist there; an empty answer is enough for the editor to run in a test.
const noRects = () => ({ length: 0, item: () => null, [Symbol.iterator]: function* () {} }) as unknown as DOMRectList
const zeroRect = () => ({ x: 0, y: 0, top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}) }) as DOMRect
if (typeof Range !== 'undefined') {
  Range.prototype.getClientRects ??= noRects
  Range.prototype.getBoundingClientRect ??= zeroRect
}
if (typeof Element !== 'undefined') Element.prototype.getClientRects ??= noRects
if (typeof document !== 'undefined') document.elementFromPoint ??= () => null
