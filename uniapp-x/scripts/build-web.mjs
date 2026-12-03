import { spawnSync } from 'node:child_process'
import { statSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parseArgs } from 'node:util'

const require = createRequire(import.meta.url)
const projectRoot = fileURLToPath(new URL('..', import.meta.url))
const { values } = parseArgs({ options: { outDir: { type: 'string' } } })
const output = resolve(projectRoot, values.outDir ?? 'dist/build/h5')
const entry = resolve(output, 'index.html')
const previousEntry = statSync(entry, { throwIfNoEntry: false })
const compilerRoot = dirname(require.resolve('@dcloudio/vite-plugin-uni/package.json'))
const result = spawnSync(process.execPath, [resolve(compilerRoot, 'bin/uni.js'), 'build', '-p', 'h5'], {
  cwd: projectRoot,
  env: {
    ...process.env,
    UNI_APP_X: 'true',
    UNI_PROJECT_TYPE: 'cli',
    UNI_INPUT_DIR: projectRoot,
    UNI_OUTPUT_DIR: output,
  },
  stdio: 'inherit',
})
if (result.error) throw result.error
if (result.status !== 0) process.exit(result.status ?? 1)
const builtEntry = statSync(entry, { throwIfNoEntry: false })
if (!builtEntry?.isFile() || builtEntry.mtimeMs === previousEntry?.mtimeMs) {
  throw new Error(`uni-app x did not produce the H5 entry in ${output}`)
}
