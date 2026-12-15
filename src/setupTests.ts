import '@testing-library/jest-dom'

import { configure } from '@testing-library/react'

// The suite runs many files in parallel. On a busy machine a page can take longer than the 1000 ms default
// to render, so findBy and waitFor give a page 5 s before they fail. A passing test is not slower: they
// return as soon as the condition holds. (UserManagement's "asks the server for another page" was the case.)
configure({ asyncUtilTimeout: 5000 })
