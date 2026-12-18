(() => {
  const form = document.getElementById('pcm-pilot-form')
  const wait = document.getElementById('pcm-wait-panel')
  const status = document.getElementById('pcm-pilot-status')
  if (!form || !wait || !status) return

  wait.hidden = false
  wait.addEventListener('click', async () => {
    if (!form.reportValidity()) return

    const bytes = crypto.getRandomValues(new Uint8Array(16))
    const attempt = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
    const prepared = new FormData(form)
    prepared.set('pcm_attempt', attempt)
    const check = new URLSearchParams()
    for (const name of ['pcm_plan', 'pcm_csrf', 'pcm_attempt']) check.set(name, prepared.get(name))
    const controls = [...form.querySelectorAll('input, button')]
    controls.forEach(control => { control.disabled = true })

    const exchange = async (data, action) => {
      data.set('pcm_action', action)
      const reply = await fetch(location.href, { method: 'POST', body: data, cache: 'no-store' })
      if (!reply.ok) throw new Error('The shop rejected the request.')
      const markup = new DOMParser().parseFromString(await reply.text(), 'text/html')
      const gate = markup.querySelector('[data-pcm-gate]')?.dataset.pcmGate
      if (!gate) throw new Error('The plan or administrator session could not be verified.')
      return gate
    }

    let submitted = false
    try {
      status.textContent = 'Checking the approved ZIP…'
      await exchange(prepared, 'prepare_zip')
      status.textContent = 'Ready. Open the plan in the central panel and click Execute. Keep this tab open.'
      for (let tick = 0; tick < 120; tick++) {
        await new Promise(resolve => setTimeout(resolve, 5000))
        if (await exchange(check, 'dispatch_status') !== 'execute') continue
        const field = document.createElement('input')
        field.type = 'hidden'
        field.name = 'pcm_attempt'
        field.value = attempt
        form.append(field)
        controls.forEach(control => { control.disabled = false })
        submitted = true
        form.requestSubmit(form.querySelector('[value="apply_zip"]'))
        return
      }
      status.textContent = 'The wait ended. Cancel this plan in the panel and prepare a new one.'
    } catch (error) {
      status.textContent = error.message
    } finally {
      if (!submitted) controls.forEach(control => { control.disabled = false })
    }
  })
})()
