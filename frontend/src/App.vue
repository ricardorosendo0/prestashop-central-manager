<script setup>
import { computed, onMounted, ref } from 'vue'

const appBase = document.querySelector('meta[name=pcm-base]')?.content ?? ''
const queryRouting = document.querySelector('meta[name=pcm-routing]')?.content === 'query'
const apiUrl = path => queryRouting ? appBase + '/index.php?route=' + encodeURIComponent(path) : appBase + path
const connectorEndpoint = window.location.origin + appBase + (queryRouting ? '/index.php' : '')
const session = ref(null)
const dashboard = ref(null)
const users = ref([])
const tab = ref('Resumen')
const error = ref('')
const notice = ref('')
const busy = ref(false)
const login = ref({ email: '', password: '' })
const editor = ref(null)
const pairing = ref(null)
const inventory = ref(null)
const confirmation = ref(null)
const freshModuleScan = computed(() => {
  const scanAt = inventory.value?.connection.inventory.moduleScanAt
  return scanAt && scanAt >= Date.now() / 1000 - 86400 ? scanAt : null
})
const updateShopId = ref(null)
const updateHistory = ref([])
const updateDraft = ref({ component: null, source: 'catalog', targetVersion: '' })
const updateShop = computed(() => dashboard.value?.shops.find(shop => shop.id === updateShopId.value))
const updateComponents = computed(() => {
  const report = updateShop.value?.connection.inventory
  if (!report) return []
  const components = report.modules.map(module => ({ kind: 'module', ...module }))
  if (report.theme?.version) components.unshift({ kind: 'theme', ...report.theme })
  return components
})
const updateStatuses = {
  planned: 'Planificada',
  queued: 'ZIP autorizado',
  ready: 'Tienda lista',
  dispatched: 'Orden enviada',
  running: 'En ejecución',
  applied: 'Actualizada',
  review: 'Requiere revisión',
  reviewed: 'Revisada',
  observed: 'Versión de destino observada',
  cancelled: 'Cancelada',
}

const statusLabels = {
  online: 'En línea', degraded: 'Degradada', stale: 'Sin señal reciente',
  paired: 'Emparejada', pending: 'Pendiente', revoked: 'Revocada', unpaired: 'Sin conexión',
}
const activityLabels = {
  'admin.created': 'Administrador creado', 'client.created': 'Cliente creado',
  'client.updated': 'Cliente editado', 'client.deleted': 'Cliente eliminado',
  'shop.created': 'Tienda creada', 'shop.updated': 'Tienda editada', 'shop.deleted': 'Tienda eliminada',
  'user.created': 'Usuario creado', 'user.password_changed': 'Contraseña cambiada',
  'user.deleted': 'Usuario eliminado', 'connection.code_issued': 'Código de emparejamiento emitido',
  'connection.paired': 'Tienda emparejada', 'connection.revoked': 'Conexión revocada',
  'connection.inventory_received': 'Inventario recibido',
  'update.planned': 'Actualización planificada',
  'update.observed': 'Versión de destino observada',
  'update.cancelled': 'Plan de actualización cancelado',
  'update.zip_approved': 'Paquete ZIP autorizado',
  'update.ready': 'Tienda lista para actualizar',
  'update.dispatched': 'Ejecución ordenada desde el panel',
  'update.started': 'Actualización iniciada',
  'update.applied': 'Actualización aplicada',
  'update.review': 'Actualización pendiente de revisión',
  'update.reviewed': 'Revisión de actualización registrada',
}
const tabs = computed(() => ['Resumen', 'Clientes', 'Tiendas', 'Actividad', ...(session.value?.user?.admin ? ['Usuarios'] : [])])
const counters = computed(() => {
  const shops = dashboard.value?.shops ?? []
  return [
    { name: 'Clientes', value: dashboard.value?.clients.length ?? 0 },
    { name: 'Tiendas', value: shops.length },
    { name: 'En línea', value: shops.filter(shop => shop.connection.status === 'online').length },
    { name: 'Requieren atención', value: shops.filter(shop => ['degraded', 'stale', 'revoked'].includes(shop.connection.status)).length },
  ]
})

async function api(path, options = {}) {
  const response = await fetch(apiUrl(path), {
    ...options,
    headers: { Accept: 'application/json', ...(options.headers ?? {}) },
  })
  if (!response.ok) {
    const data = await response.json().catch(() => null)
    if (response.status === 401 && path !== '/api/login' && session.value?.user) {
      clearSession()
      const guest = await api('/api/session').catch(() => null)
      if (guest && !guest.user) session.value = guest
    }
    throw new Error(data?.error ?? (response.status === 403 ? 'Acceso denegado.' : 'No se pudo completar la solicitud.'))
  }
  if (response.status === 204) return null
  return response.json()
}

async function run(action) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await action()
  } catch (failure) {
    error.value = failure.message
  } finally {
    busy.value = false
  }
}

function send(path, method, data) {
  return api(path, {
    method,
    headers: { 'X-CSRF-Token': session.value.csrf, 'Content-Type': 'application/json' },
    body: data === undefined ? undefined : JSON.stringify(data),
  })
}

async function refresh() {
  session.value = await api('/api/session')
  if (session.value.user) {
    dashboard.value = await api('/api/dashboard')
    if (session.value.user.admin) users.value = await api('/api/users')
  } else {
    dashboard.value = null
    users.value = []
  }
}

function clearSession() {
  session.value = dashboard.value = editor.value = pairing.value = inventory.value = confirmation.value = null
  closeUpdates()
  users.value = []
  tab.value = 'Resumen'
}

function closeUpdates() {
  updateShopId.value = null
  updateHistory.value = []
  updateDraft.value = { component: null, source: 'catalog', targetVersion: '' }
}

function openUpdates(shop, module = null) {
  run(async () => {
    const suggested = freshModuleScan.value && module?.availableVersion
    const history = await api('/api/shops/' + shop.id + '/updates')
    closeUpdates()
    inventory.value = null
    updateShopId.value = shop.id
    updateHistory.value = history
    if (module) {
      updateDraft.value = {
        component: updateComponents.value.find(item => item.kind === 'module' && item.name === module.name),
        source: shop.connection.moduleZipPilot && module.name !== 'pcmconnector' ? 'zip' : 'catalog',
        targetVersion: suggested || '',
      }
    }
  })
}

function refreshUpdates() {
  run(async () => {
    const id = updateShopId.value
    await refresh()
    if (updateShopId.value === id && updateShop.value) updateHistory.value = await api('/api/shops/' + id + '/updates')
  })
}

function saveUpdate(event) {
  const file = event.currentTarget.elements.namedItem('packageZip')?.files?.[0]
  run(async () => {
    const { component, source, targetVersion } = updateDraft.value
    const path = '/api/shops/' + updateShopId.value + '/updates'
    const sha256 = file ? await moduleZipHash(file) : null
    const plan = await send(path, 'POST', { kind: component.kind, component: component.name, source, targetVersion })
    updateDraft.value = { component: null, source: 'catalog', targetVersion: '' }
    try {
      if (sha256) await send(path + '/' + plan.id + '/approve-zip', 'POST', { sha256 })
    } finally {
      if (session.value?.user) updateHistory.value = await api(path)
    }
    notice.value = sha256
      ? 'ZIP autorizado. Confirma la ejecución en Central Manager dentro de la tienda de pruebas.'
      : 'Plan registrado.'
  })
}

function dispatchUpdate(id) {
  run(async () => {
    const path = '/api/shops/' + updateShopId.value + '/updates'
    await send(path + '/' + id + '/dispatch', 'POST', {})
    updateHistory.value = await api(path)
    notice.value = 'Orden enviada a la tienda. Recarga el historial para consultar el resultado.'
  })
}

function cancelUpdate(id) {
  run(async () => {
    const path = '/api/shops/' + updateShopId.value + '/updates'
    await send(path + '/' + id, 'DELETE')
    updateHistory.value = await api(path)
    notice.value = 'Plan cancelado.'
  })
}

async function moduleZipHash(file) {
  if (!file.size || file.size > 20 * 1024 * 1024 || !file.name.toLowerCase().endsWith('.zip')) {
    throw new Error('Selecciona un ZIP de hasta 20 MiB.')
  }
  const digest = await window.crypto.subtle.digest('SHA-256', await file.arrayBuffer())
  return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('')
}

function approveModuleZip(id, event) {
  const input = event.currentTarget
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  run(async () => {
    const sha256 = await moduleZipHash(file)
    const path = '/api/shops/' + updateShopId.value + '/updates'
    await send(path + '/' + id + '/approve-zip', 'POST', { sha256 })
    updateHistory.value = await api(path)
    notice.value = 'ZIP autorizado. Confirma la ejecución en Central Manager dentro de la tienda de pruebas.'
  })
}

function reviewUpdate(id) {
  if (!window.confirm('Confirma que el proceso terminó en la tienda y que revisaste el módulo y su recuperación.')) return
  run(async () => {
    const path = '/api/shops/' + updateShopId.value + '/updates'
    await send(path + '/' + id + '/review', 'POST', { reviewed: true })
    updateHistory.value = await api(path)
    notice.value = 'Revisión registrada.'
  })
}

function signIn() {
  run(async () => {
    await api('/api/login', {
      method: 'POST',
      body: new URLSearchParams({ ...login.value, _csrf_token: session.value.csrf }),
    })
    login.value = { email: '', password: '' }
    await refresh()
  })
}

function signOut() {
  run(async () => {
    const response = await fetch(apiUrl('/api/logout'), {
      method: 'POST',
      body: new URLSearchParams({ _csrf_token: session.value.logoutCsrf }),
    })
    if (!response.ok) throw new Error('No se pudo cerrar la sesión.')
    clearSession()
    await refresh()
  })
}

function openEditor(kind, row = {}) {
  error.value = ''
  editor.value = { kind, ...row, password: '', clientId: row.clientId ?? dashboard.value.clients[0]?.id }
}

function save() {
  run(async () => {
    const { kind, id, name, url, clientId, email, password } = editor.value
    const body = kind === 'clients' ? { name }
      : kind === 'shops' ? { name, url, clientId }
        : id ? { password } : { email, clientId, password }
    await send('/api/' + kind + (id ? '/' + id : ''), id ? 'PUT' : 'POST', body)
    editor.value = null
    await refresh()
    notice.value = 'Cambios guardados.'
  })
}

function remove(path, title) {
  confirmation.value = { path, title }
}

function confirmRemoval() {
  run(async () => {
    await send(confirmation.value.path, 'DELETE')
    confirmation.value = null
    pairing.value = null
    inventory.value = null
    await refresh()
    notice.value = 'Operación completada.'
  })
}

function issueCode(shop) {
  run(async () => {
    pairing.value = { shop: shop.name, ...(await send('/api/shops/' + shop.id + '/connection', 'POST')) }
    await refresh()
  })
}

function date(value) {
  return value ? new Intl.DateTimeFormat('es', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—'
}

function clientName(id) {
  return dashboard.value?.clients.find(client => client.id === id)?.name ?? '—'
}

onMounted(() => run(refresh))
</script>

<template>
  <main v-if="!session?.user" class="grid min-h-screen place-items-center px-5 py-10">
    <section class="panel w-full max-w-md p-8 sm:p-10">
      <div class="mb-8 flex items-center gap-3">
        <span class="grid size-10 place-items-center rounded-xl bg-teal-800 font-bold text-white" aria-hidden="true">PC</span>
        <span class="font-bold tracking-tight">PrestaShop Central Manager</span>
      </div>
      <h1 class="text-3xl font-bold tracking-tight">Iniciar sesión</h1>
      <p v-if="error" role="alert" class="mt-4 text-sm text-red-700">{{ error }}</p>
      <form class="mt-6 grid gap-4" @submit.prevent="signIn">
        <label class="label">Correo electrónico<input v-model="login.email" class="field" type="email" autocomplete="username" required></label>
        <label class="label">Contraseña<input v-model="login.password" class="field" type="password" autocomplete="current-password" required></label>
        <button class="primary mt-2" :disabled="busy || !session">Acceder</button>
      </form>
    </section>
  </main>

  <template v-else>
    <header class="border-b border-teal-900 bg-slate-950 text-white">
      <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-8">
        <div class="flex items-center gap-3">
          <span class="grid size-10 place-items-center rounded-xl bg-teal-700 font-bold" aria-hidden="true">PC</span>
          <div><p class="font-bold">PrestaShop Central Manager</p><p class="text-sm text-slate-300">{{ session.user.tenant }}</p></div>
        </div>
        <div class="flex flex-wrap items-center gap-4 text-sm">
          <span class="text-slate-300">{{ session.user.email }}</span>
          <button class="rounded-lg border border-slate-600 px-3 py-2 hover:bg-slate-800" :disabled="busy" @click="signOut">Cerrar sesión</button>
        </div>
      </div>
    </header>
    <nav aria-label="Navegación principal" class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-7xl flex-wrap gap-2 px-5 sm:px-8">
        <button v-for="item in tabs" :key="item" :aria-current="tab === item ? 'page' : undefined"
          class="border-b-2 px-3 py-4 text-sm font-semibold"
          :class="tab === item ? 'border-teal-700 text-teal-800' : 'border-transparent text-slate-600 hover:text-teal-800'"
          @click="tab = item; editor = pairing = inventory = confirmation = null; closeUpdates()">{{ item }}</button>
      </div>
    </nav>
    <main v-if="dashboard" class="mx-auto grid max-w-7xl gap-5 px-5 py-8 sm:px-8">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-3xl font-bold tracking-tight">{{ tab }}</h1>
        <button v-if="session.user.admin && tab === 'Clientes'" class="primary" @click="openEditor('clients')">Nuevo cliente</button>
        <button v-if="session.user.admin && tab === 'Tiendas'" class="primary" :disabled="!dashboard.clients.length" @click="openEditor('shops')">Nueva tienda</button>
        <button v-if="session.user.admin && tab === 'Usuarios'" class="primary" :disabled="!dashboard.clients.length" @click="openEditor('users')">Nuevo usuario</button>
        <button v-if="tab === 'Resumen' || tab === 'Actividad'" class="secondary" :disabled="busy" @click="run(refresh)">Actualizar</button>
      </div>
      <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ error }}</p>
      <p v-if="notice" role="status" class="rounded-lg bg-teal-50 p-3 text-sm text-teal-800">{{ notice }}</p>

      <section v-if="editor" class="panel" aria-label="Formulario de edición">
        <h2 class="mb-4 text-lg font-bold">{{ editor.id ? 'Editar registro' : 'Crear registro' }}</h2>
        <form class="grid max-w-xl gap-4" @submit.prevent="save">
          <label v-if="editor.kind !== 'users'" class="label">Nombre<input v-model.trim="editor.name" class="field" maxlength="120" required></label>
          <label v-if="editor.kind === 'shops'" class="label">URL HTTPS<input v-model.trim="editor.url" class="field" type="url" placeholder="https://tienda.example" required></label>
          <label v-if="editor.kind !== 'clients' && !editor.id" class="label">Cliente
            <select v-model="editor.clientId" class="field" required>
              <option v-for="client in dashboard.clients" :key="client.id" :value="client.id">{{ client.name }}</option>
            </select>
          </label>
          <label v-if="editor.kind === 'users' && !editor.id" class="label">Correo electrónico<input v-model.trim="editor.email" class="field" type="email" required></label>
          <label v-if="editor.kind === 'users'" class="label">Contraseña
            <input v-model="editor.password" class="field" type="password" autocomplete="new-password" minlength="12" required>
          </label>
          <div class="flex gap-2"><button class="primary" :disabled="busy">Guardar</button><button type="button" class="secondary" @click="editor = null">Cancelar</button></div>
        </form>
      </section>

      <section v-if="confirmation" class="panel">
        <h2 class="font-bold">{{ confirmation.title }}</h2>
        <div class="mt-3 flex gap-2">
          <button class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white" :disabled="busy" @click="confirmRemoval">Confirmar</button>
          <button class="secondary" @click="confirmation = null">Cancelar</button>
        </div>
      </section>

      <section v-if="pairing" class="panel">
        <div class="flex items-center justify-between gap-3">
          <h2 class="font-bold">Emparejar {{ pairing.shop }}</h2>
          <button class="secondary" @click="pairing = null">Cerrar</button>
        </div>
        <p class="mt-2 text-sm text-slate-600">Introduce estos valores en la configuración del conector. Caduca {{ date(pairing.expiresAt) }}.</p>
        <dl class="mt-3 grid gap-2 text-sm">
          <div><dt class="font-semibold">URL del panel</dt><dd class="font-mono break-all">{{ connectorEndpoint }}</dd></div>
          <div><dt class="font-semibold">ID de conexión</dt><dd class="font-mono break-all">{{ pairing.id }}</dd></div>
          <div><dt class="font-semibold">Código de emparejamiento</dt><dd class="font-mono break-all">{{ pairing.code }}</dd></div>
        </dl>
      </section>

      <template v-if="tab === 'Resumen'">
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <section v-for="item in counters" :key="item.name" class="panel">
            <h2 class="text-sm font-semibold text-slate-600">{{ item.name }}</h2>
            <p class="mt-2 text-3xl font-bold tabular-nums">{{ item.value }}</p>
          </section>
        </div>
        <section v-if="dashboard.example" class="rounded-2xl border border-dashed border-slate-300 bg-white p-5">
          <h2 class="font-bold">Ejemplo simulado</h2>
          <p class="mt-1 text-sm text-slate-600">{{ dashboard.example.online }} tiendas en línea y {{ dashboard.example.offline }} sin conexión. Estos datos ilustran cómo se verá un panel con tiendas conectadas.</p>
        </section>
      </template>

      <section v-if="tab === 'Clientes'" class="panel overflow-x-auto">
        <p v-if="!dashboard.clients.length" class="text-sm text-slate-600">Aún no hay clientes.</p>
        <table v-else class="w-full text-left text-sm">
          <thead class="border-b border-slate-200 text-slate-600"><tr><th scope="col" class="pb-3">Nombre</th><th v-if="session.user.admin" scope="col" class="pb-3 text-right">Acciones</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="client in dashboard.clients" :key="client.id">
              <th scope="row" class="py-4 font-semibold">{{ client.name }}</th>
              <td v-if="session.user.admin" class="space-x-3 text-right"><button class="link" @click="openEditor('clients', client)">Editar</button><button class="danger" @click="remove('/api/clients/' + client.id, '¿Eliminar ' + client.name + '?')">Eliminar</button></td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="tab === 'Tiendas'" class="panel overflow-x-auto">
        <p v-if="!dashboard.shops.length" class="text-sm text-slate-600">Aún no hay tiendas.</p>
        <table v-else class="w-full min-w-[40rem] text-left text-sm">
          <thead class="border-b border-slate-200 text-slate-600"><tr><th scope="col" class="pb-3">Tienda</th><th scope="col" class="pb-3">Cliente</th><th scope="col" class="pb-3">Conexión</th><th scope="col" class="pb-3 text-right">Acciones</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="shop in dashboard.shops" :key="shop.id">
              <th scope="row" class="py-4 pr-3"><span class="block font-semibold">{{ shop.name }}</span><span class="text-xs font-normal text-slate-500">{{ shop.url }}</span></th>
              <td class="pr-3">{{ clientName(shop.clientId) }}</td>
              <td class="pr-3">
                <span class="inline-block rounded-full px-2 py-1 text-xs font-semibold" :class="shop.connection.status === 'online' ? 'bg-teal-100 text-teal-900' : 'bg-slate-100 text-slate-700'">{{ statusLabels[shop.connection.status] }}</span>
                <p v-if="shop.connection.lastSeenAt" class="mt-1 text-xs text-slate-500">{{ date(shop.connection.lastSeenAt) }}</p>
              </td>
              <td><div class="flex flex-wrap justify-end gap-x-3 gap-y-1">
                <button v-if="shop.connection.inventory" class="link" @click="inventory = shop; closeUpdates()">Inventario</button>
                <template v-if="session.user.admin">
                  <button class="link" :disabled="busy" @click="openUpdates(shop)">Actualizaciones</button>
                  <button class="link" @click="openEditor('shops', shop)">Editar</button>
                  <button v-if="['unpaired', 'revoked', 'pending'].includes(shop.connection.status)" class="link" :disabled="busy" @click="issueCode(shop)">Emitir código</button>
                  <button v-if="!['unpaired', 'revoked'].includes(shop.connection.status)" class="danger" @click="remove('/api/shops/' + shop.id + '/connection', '¿Revocar la conexión de ' + shop.name + '?')">Revocar</button>
                  <button class="danger" @click="remove('/api/shops/' + shop.id, '¿Eliminar ' + shop.name + '?')">Eliminar</button>
                </template>
              </div></td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="tab === 'Tiendas' && updateShop" class="panel">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="font-bold">Actualizaciones de {{ updateShop.name }}</h2>
          <div class="flex gap-2">
            <button class="secondary" :disabled="busy" @click="refreshUpdates">Recargar</button>
            <button class="secondary" :disabled="busy" @click="closeUpdates">Cerrar</button>
          </div>
        </div>
        <p class="mt-2 text-sm text-slate-600">Autoriza el ZIP y prepara el mismo archivo en la tienda de pruebas. Cuando aparezca «Tienda lista», pulsa «Ejecutar» aquí.</p>
        <form v-if="updateShop.connection.status === 'online' && updateComponents.length" class="mt-4 grid gap-3 sm:grid-cols-3" @submit.prevent="saveUpdate">
          <label class="label">Componente
            <select v-model="updateDraft.component" class="field" required>
              <option :value="null" disabled>Seleccionar</option>
              <option v-for="item in updateComponents" :key="item.kind + item.name" :value="item">{{ item.kind === 'theme' ? 'Tema' : 'Módulo' }} · {{ item.name }} ({{ item.version }})</option>
            </select>
          </label>
          <label class="label">Fuente prevista
            <select v-model="updateDraft.source" class="field">
              <option value="catalog">Catálogo oficial</option><option value="zip">ZIP autorizado</option>
            </select>
          </label>
          <label class="label">Versión de destino
            <input v-model.trim="updateDraft.targetVersion" class="field" required maxlength="64">
          </label>
          <label v-if="updateDraft.source === 'zip' && updateDraft.component?.kind === 'module' && updateDraft.component.name !== 'pcmconnector' && updateShop.connection.moduleZipPilot" class="label sm:col-span-3">
            Paquete ZIP (opcional)
            <input type="file" name="packageZip" class="field" accept=".zip" :disabled="busy">
          </label>
          <div class="sm:col-span-3"><button type="submit" class="primary" :disabled="busy || !updateDraft.component">Guardar plan</button></div>
        </form>
        <p v-else class="mt-4 text-sm text-slate-600">Para registrar un plan, la tienda debe estar en línea y haber enviado su inventario.</p>
        <ul v-if="updateHistory.length" class="mt-5 divide-y divide-slate-100">
          <li v-for="entry in updateHistory" :key="entry.id" class="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
            <div>
              <p class="font-semibold">{{ entry.component }} · {{ entry.currentVersion }} → {{ entry.targetVersion }}</p>
              <p v-if="entry.packageFilename && ['queued', 'ready', 'dispatched'].includes(entry.status)" class="break-all text-slate-600">ZIP para la tarea programada <code>{{ entry.packageFilename }}</code></p>
              <p class="text-slate-600">{{ updateStatuses[entry.status] }} · {{ entry.source === 'zip' ? 'ZIP autorizado' : 'Catálogo oficial' }} · {{ date(entry.closedAt ?? entry.createdAt) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
              <template v-if="['queued', 'ready', 'dispatched'].includes(entry.status)">
                <p class="text-slate-600">Plan {{ entry.id }} · autorización hasta {{ date(entry.approvalExpiresAt) }}</p>
              </template>
              <label v-if="['planned', 'queued'].includes(entry.status) && entry.kind === 'module' && entry.source === 'zip' && entry.component !== 'pcmconnector' && updateShop.connection.moduleZipPilot" class="label">
                Autorizar ZIP
                <input type="file" class="field" accept=".zip" :disabled="busy" @change="approveModuleZip(entry.id, $event)">
              </label>
              <button v-if="entry.status === 'ready'" class="primary" :disabled="busy" @click="dispatchUpdate(entry.id)">Ejecutar</button>
              <button v-if="['planned', 'queued', 'ready', 'dispatched'].includes(entry.status)" class="link danger" :disabled="busy" @click="cancelUpdate(entry.id)">Cancelar plan</button>
              <button v-if="entry.status === 'review' || (entry.status === 'running' && Date.parse(entry.approvalExpiresAt) + 900000 <= Date.now())"
                class="link" :disabled="busy" @click="reviewUpdate(entry.id)">Cerrar revisión</button>
            </div>
          </li>
        </ul>
        <p v-else class="mt-5 text-sm text-slate-600">Aún no hay planes para esta tienda.</p>
      </section>

      <section v-if="tab === 'Tiendas' && inventory" class="panel">
        <div class="flex items-center justify-between gap-3"><h2 class="font-bold">Inventario de {{ inventory.name }}</h2><button class="secondary" @click="inventory = null">Cerrar</button></div>
        <p class="mt-2 text-sm text-slate-600">PrestaShop {{ inventory.connection.inventory.prestashop }} · PHP {{ inventory.connection.inventory.php }}</p>
        <dl v-if="inventory.connection.inventory.theme" class="mt-4 flex flex-wrap gap-x-3 text-sm">
          <dt class="font-semibold">Tema activo</dt>
          <dd>{{ inventory.connection.inventory.theme.name }} · {{ inventory.connection.inventory.theme.version ?? 'Versión sin informar' }}</dd>
        </dl>
        <p v-if="freshModuleScan" class="mt-3 text-sm text-slate-600">
          Consulta del gestor de módulos · {{ date(new Date(freshModuleScan * 1000)) }}
        </p>
        <p v-else class="mt-3 text-sm text-slate-600">Para ver versiones sugeridas, usa la consulta de actualizaciones en el conector de la tienda.</p>
        <table class="mt-4 w-full text-left text-sm">
          <thead class="border-b border-slate-200 text-slate-600"><tr><th scope="col" class="pb-3">Módulo</th><th scope="col" class="pb-3">Versión</th><th scope="col" class="pb-3">Versión sugerida</th><th scope="col" class="pb-3">Estado</th><th v-if="session.user.admin && inventory.connection.status === 'online'" scope="col" class="pb-3">Acciones</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="module in inventory.connection.inventory.modules" :key="module.name">
              <th scope="row" class="py-2 font-medium">{{ module.name }}</th><td>{{ module.version }}</td><td>{{ (freshModuleScan && module.availableVersion) || "—" }}</td><td>{{ module.enabled ? 'Activo' : 'Inactivo' }}</td>
              <td v-if="session.user.admin && inventory.connection.status === 'online'">
                <button class="link" :disabled="busy" :aria-label="'Preparar actualización de ' + module.name"
                  @click="openUpdates(inventory, module)">Preparar actualización</button>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="tab === 'Actividad' || tab === 'Resumen'" class="panel">
        <h2 v-if="tab === 'Resumen'" class="mb-3 text-lg font-bold">Actividad reciente</h2>
        <p v-if="!dashboard.activity.length" class="text-sm text-slate-600">Aún no hay actividad.</p>
        <ul v-else class="divide-y divide-slate-100">
          <li v-for="entry in (tab === 'Resumen' ? dashboard.activity.slice(0, 5) : dashboard.activity)" :key="entry.id" class="flex flex-wrap justify-between gap-1 py-3 text-sm">
            <span class="font-semibold">{{ activityLabels[entry.action] ?? entry.action }}<span v-if="entry.clientId" class="ml-2 font-normal text-slate-500">{{ clientName(entry.clientId) }}</span></span>
            <time :datetime="entry.at" class="text-slate-500">{{ date(entry.at) }}</time>
          </li>
        </ul>
      </section>

      <section v-if="tab === 'Usuarios'" class="panel">
        <p v-if="!users.length" class="text-sm text-slate-600">Aún no hay usuarios de cliente.</p>
        <ul v-else class="divide-y divide-slate-100">
          <li v-for="account in users" :key="account.id" class="flex flex-wrap items-center justify-between gap-2 py-3">
            <div class="text-sm"><span class="font-semibold">{{ account.email }}</span><span class="ml-2 text-slate-500">{{ clientName(account.clientId) }}</span></div>
            <div class="space-x-3"><button class="link" @click="openEditor('users', account)">Cambiar contraseña</button><button class="danger" @click="remove('/api/users/' + account.id, '¿Eliminar ' + account.email + '?')">Eliminar</button></div>
          </li>
        </ul>
      </section>
    </main>
    <p v-else-if="error" role="alert" class="mx-auto max-w-7xl px-5 py-8 text-red-700">{{ error }}</p>
  </template>
</template>
