module.exports = {
  root: true,
  env: { browser: true, es2020: true },
  extends: [
    'eslint:recommended',
    'plugin:@typescript-eslint/recommended',
    'plugin:react-hooks/recommended',
  ],
  ignorePatterns: ['dist', '.eslintrc.cjs', 'backend/public/app/**'],
  parser: '@typescript-eslint/parser',
  plugins: ['react-refresh', 'jsx-a11y'],
  rules: {
    'react-refresh/only-export-components': [
      'warn',
      { allowConstantExport: true },
    ],
    '@typescript-eslint/no-explicit-any': 'error',
    'jsx-a11y/alt-text': 'error',
    'jsx-a11y/anchor-is-valid': 'error',
    'jsx-a11y/no-redundant-roles': 'error',
    'max-lines': [
      'error',
      { max: 500, skipBlankLines: true, skipComments: true },
    ],
    'max-lines-per-function': [
      'error',
      { max: 300, skipBlankLines: true, skipComments: true },
    ],
  },
  overrides: [
    {
      files: [
        'src/pages/public/LandingPage.tsx',
        'src/pages/student/Dashboard.tsx',
      ],
      rules: {
        'max-lines': [
          'error',
          { max: 1000, skipBlankLines: true, skipComments: true },
        ],
      },
    },
    {
      files: ['src/pages/student/Dashboard.tsx'],
      rules: {
        'max-lines-per-function': [
          'error',
          { max: 700, skipBlankLines: true, skipComments: true },
        ],
      },
    },
    {
      files: [
        'src/pages/admin/CourseCurriculum.tsx',
        'src/pages/onboarding/SelectCourse.tsx',
      ],
      rules: {
        'max-lines-per-function': [
          'error',
          { max: 400, skipBlankLines: true, skipComments: true },
        ],
      },
    },
  ],
}
