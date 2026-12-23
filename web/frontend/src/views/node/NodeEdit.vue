<script setup lang="ts">
// 节点编辑/创建
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, Refresh } from '@element-plus/icons-vue'
import { createNode, getNode, updateNode, type NodePayload } from '@/api/node'
import PublicationFields from '@/components/PublicationFields.vue'
import { useAuthStore } from '@/stores/auth'
import { countryOptions, getProvincesByCountry } from '@/data/regions'
import type { NodeTag } from '@/types'

const route = useRoute()
const router = useRouter()
const existingToken = ref(false)
const existingLogin = ref(false)
const auth = useAuthStore()

// 是否编辑模式
const isEdit = computed(() => !!route.params.id)
const nodeId = computed(() => Number(route.params.id) || 0)
const submitting = ref(false)
const loading = ref(false)
const lastRefreshedAt = ref('')

// 标签是否可修改：仅 superadmin/admin 可改（operator 编辑时锁定，避免静默失效）
const canEditTag = computed(
  () => !isEdit.value || auth.isSuperAdmin || auth.isAdmin
)

// 表单数据
const form = reactive<NodePayload>({
  name: '',
  tag: 'private',
  region: '',
  country: '',
  server_addr: '',
  server_port: 7000,
  api_base_url: '',
  api_user: '',
  api_password: '',
  node_token: '',
  admin_secret: '',
  auth_token: '',
  description: '',
  is_free: false,
  bandwidth_limit: '',
  dashboard_url: '',
  public_fields: 0,
  dashboard_token: '',
  is_public: false,
})

// 标签选项
const tagOptions: { label: string; value: NodeTag }[] = [
  { label: '官方', value: 'official' },
  { label: '公共', value: 'public' },
  { label: '私有', value: 'private' },
]

// 地区（省）选项：根据所选国家联动
const regionOptions = computed(() =>
  getProvincesByCountry(form.country).map((name) => ({ label: name, value: name }))
)

// 切换国家时清空地区
function handleCountryChange() {
  form.region = ''
}

// 生成随机 auth.token（16 字节 → 32 位 hex），用于 frpc 连接 frps 鉴权
function genAuthToken(): string {
  const bytes = new Uint8Array(16)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

// 生成随机 Admin API 签名密钥（32 字节 → 64 位 hex），独立于 node_token
function genAdminSecret(): string {
  const bytes = new Uint8Array(32)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

// 生成随机 Dashboard Token（32 位大小写英文+数字）
function genDashboardToken(): string {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
  const bytes = new Uint8Array(32)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => chars[b % chars.length]).join('')
}

// 随机生成 Dashboard Token 并填入表单
function handleGenDashboardToken() {
  form.dashboard_token = genDashboardToken()
}

// 表单 ref
const formRef = ref()

// URL 格式校验（api_base_url / dashboard_url）
const urlValidator = (_rule: any, value: string, callback: (err?: Error) => void) => {
  if (!value || value === '') return callback()
  if (!/^https?:\/\/.+/i.test(value)) {
    return callback(new Error('请输入合法的 URL，以 http:// 或 https:// 开头'))
  }
  return callback()
}

// 校验规则
const rules = {
  name: [
    { required: true, message: '请输入节点名称', trigger: 'blur' },
    { min: 2, max: 100, message: '长度 2-100 个字符', trigger: 'blur' },
  ],
  tag: [{ required: true, message: '请选择标签', trigger: 'change' }],
  server_addr: [
    { required: true, message: '请输入服务器地址', trigger: 'blur' },
    { max: 255, message: '长度不能超过 255 个字符', trigger: 'blur' },
  ],
  server_port: [
    { required: true, message: '请输入服务器端口', trigger: 'blur' },
    {
      validator: (_rule: any, value: number, callback: (err?: Error) => void) => {
        if (value < 1 || value > 65535) {
          return callback(new Error('端口范围 1-65535'))
        }
        return callback()
      },
      trigger: 'blur',
    },
  ],
  api_base_url: [
    { required: true, message: '请输入 API 基础 URL', trigger: 'blur' },
    { validator: urlValidator, trigger: 'blur' },
  ],
  api_user: [
    { required: true, message: '请输入 API 用户名', trigger: 'blur' },
    { max: 100, message: '长度不能超过 100 个字符', trigger: 'blur' },
  ],
  api_password: [{ max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' }],
  node_token: [
    { max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' },
  ],
  admin_secret: [
    { max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' },
  ],
  auth_token: [
    { max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' },
  ],
  description: [{ max: 1000, message: '长度不能超过 1000 个字符', trigger: 'blur' }],
  region: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  country: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  bandwidth_limit: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  dashboard_url: [{ validator: urlValidator, trigger: 'blur' }],
  dashboard_token: [{ max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' }],
}

// 加载节点信息（编辑模式）
async function loadNode() {
  if (!isEdit.value) return
  loading.value = true
  try {
    const node = await getNode(nodeId.value)
    form.name = node.name
    form.tag = node.tag
    form.region = node.region
    form.country = node.country
    form.server_addr = node.server_addr
    form.server_port = node.server_port
    form.api_base_url = node.api_base_url
    form.api_user = node.api_user
    // api_password、node_token、admin_secret 留空表示不修改
    form.api_password = ''
    form.node_token = ''
    form.admin_secret = ''
    form.description = node.description
    form.is_free = node.is_free
    form.bandwidth_limit = node.bandwidth_limit
    form.dashboard_url = node.dashboard_url
    form.public_fields = node.public_fields || 0
    existingLogin.value = Boolean(node.dashboard_token || node.has_dashboard_token)
    existingToken.value = Boolean(node.has_auth_token)
    // dashboard_token 明文仅写权限角色回显；viewer 收到空值时留空（后端空串=不修改）
    form.dashboard_token = node.dashboard_token || ''
    form.token_refresh_hours = node.token_refresh_hours ?? 0
    form.is_public = !!node.is_public
    lastRefreshedAt.value = node.token_refreshed_at ?? ''
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点失败')
  } finally {
    loading.value = false
  }
}

// 提交
async function handleSubmit() {
  if (!formRef.value) return
  try {
    await formRef.value.validate()
  } catch {
    return
  }
  submitting.value = true
  try {
    // 构建提交数据：编辑模式下，空密码字段不提交
    const payload: NodePayload = { ...form }
    if (isEdit.value) {
      if (!payload.api_password) delete payload.api_password
      if (!payload.node_token) delete payload.node_token
      if (!payload.admin_secret) delete payload.admin_secret
      // dashboard_token 留空表示不修改（viewer 无明文回显时不误清空已发布 Token）
      if (!payload.dashboard_token) delete payload.dashboard_token
      // auth.token 由节点配置编辑页管理，编辑模式不提交
      delete payload.auth_token
    } else {
      // 创建模式：auth.token 为空则自动生成，确保 installCommand 能输出 --token
      if (!payload.auth_token) {
        payload.auth_token = genAuthToken()
      }
      // 创建模式：admin_secret 为空则自动生成（独立于 node_token）
      if (!payload.admin_secret) {
        payload.admin_secret = genAdminSecret()
      }
    }
    let targetId = 0
    if (isEdit.value) {
      await updateNode(nodeId.value, payload)
      ElMessage.success('更新成功')
      targetId = nodeId.value
    } else {
      const created = await createNode(payload)
      ElMessage.success('创建成功，已生成一键安装脚本')
      targetId = created.id
    }
    // 保存后跳转详情页，便于查看一键安装脚本
    if (targetId) {
      router.push(`/nodes/${targetId}`)
    } else {
      router.push('/nodes')
    }
  } catch (e: any) {
    ElMessage.error(e.message || '保存失败')
  } finally {
    submitting.value = false
  }
}

// 取消
function handleCancel() {
  router.back()
}

onMounted(loadNode)
</script>

<template>
  <div class="app-container" v-loading="loading">
    <div class="mb-16">
      <el-button :icon="ArrowLeft" @click="handleCancel">返回</el-button>
      <span class="page-title">{{ isEdit ? '编辑节点' : '新建节点' }}</span>
    </div>

    <el-card shadow="never">
      <el-form
        ref="formRef"
        :model="form"
        :rules="rules"
        label-width="120px"
        style="max-width: 720px"
      >
        <el-form-item label="节点名称" prop="name">
          <el-input v-model="form.name" placeholder="请输入节点名称" maxlength="100" show-word-limit />
          <span class="form-tip">节点唯一标识，用于后台识别与展示；长度 2-100，创建后不可与其他节点重名</span>
        </el-form-item>
        <el-form-item label="标签" prop="tag">
          <el-select
            v-model="form.tag"
            placeholder="请选择标签"
            style="width: 100%"
            :disabled="!canEditTag"
          >
            <el-option
              v-for="o in tagOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
          <span class="form-tip">
            节点分类：官方 / 公共 / 私有（自建）。
            仅 superadmin/admin 可修改标签；operator 提交时固定为「私有」，避免越权伪装官方节点
          </span>
        </el-form-item>
        <el-form-item label="国家/地区" prop="country">
          <el-select
            v-model="form.country"
            placeholder="请选择国家/地区"
            filterable
            clearable
            style="width: 100%"
            @change="handleCountryChange"
          >
            <el-option
              v-for="o in countryOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
          <span class="form-tip">节点所在国家/地区（选填），用于前台节点目录按地域筛选与展示</span>
        </el-form-item>
        <el-form-item label="地区（省）" prop="region">
          <el-select
            v-model="form.region"
            placeholder="请选择省/州，或直接输入"
            filterable
            clearable
            allow-create
            default-first-option
            style="width: 100%"
          >
            <el-option
              v-for="o in regionOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
          <span class="form-tip">节点所在省份/州（选填），与国家联动；可直接输入自定义地区名</span>
        </el-form-item>
        <el-form-item label="服务器地址" prop="server_addr">
          <el-input v-model="form.server_addr" placeholder="如：1.2.3.4 或 example.com" maxlength="255" />
          <span class="form-tip">
            节点服务器公网 IP 或域名（必填）。后台将用它对节点做 TCP 连通性检测，
            并作为 frpc 客户端的连接地址
          </span>
        </el-form-item>
        <el-form-item label="服务器端口" prop="server_port">
          <el-input-number v-model="form.server_port" :min="1" :max="65535" />
          <span class="form-tip">
            frps 监听端口（必填，1-65535，默认 7000）。install.sh 安装时以 --bind-port 写入 frps.toml
          </span>
        </el-form-item>
        <el-form-item label="API 基础 URL" prop="api_base_url">
          <el-input
            v-model="form.api_base_url"
            placeholder="如：http://1.2.3.4:7500"
            maxlength="500"
          />
          <span class="form-tip">
            frps Dashboard 地址（必填，须以 http:// 或 https:// 开头）。
            后台通过该地址调用 frps 管理 API 做健康检测、拉取 server-info / clients / proxies
          </span>
        </el-form-item>
        <el-form-item label="API 用户名" prop="api_user">
          <el-input v-model="form.api_user" placeholder="frps dashboard 用户名" maxlength="100" />
          <span class="form-tip">
            Dashboard 登录用户名（必填）。用于后台以 BasicAuth 访问 frps 管理 API，
            需与 frps.toml 中 webServer.user 一致
          </span>
        </el-form-item>
        <el-form-item label="API 密码" prop="api_password">
          <el-input
            v-model="form.api_password"
            type="password"
            show-password
            :placeholder="isEdit ? '留空表示不修改' : '请输入 API 密码'"
            maxlength="256"
          />
          <span class="form-tip">
            Dashboard 登录密码（创建必填，编辑留空不修改）。
            AES-256-GCM 加密存储，后台用于 BasicAuth 访问 frps 管理 API
          </span>
        </el-form-item>
        <el-form-item label="节点 Token" prop="node_token">
          <el-input
            v-model="form.node_token"
            type="password"
            show-password
            :placeholder="isEdit ? '留空表示不修改' : '留空将自动生成'"
            maxlength="256"
          />
          <span class="form-tip">
            节点心跳上报鉴权 Token（X-Node-Token）。创建留空自动生成 32 位随机串，
            需与 install.sh 的 --report-token 一致；AES-256-GCM 加密存储
          </span>
        </el-form-item>
        <el-form-item label="Admin 密钥" prop="admin_secret">
          <el-input
            v-model="form.admin_secret"
            type="password"
            show-password
            :placeholder="isEdit ? '留空表示不修改' : '留空将自动生成'"
            maxlength="256"
          />
          <span class="form-tip">
            Admin API 签名密钥，独立于节点 Token，用于后台远程下发配置时的 HMAC-SHA256 签名
            （X-Admin-Token）。创建留空自动生成 64 位随机串；需与 install.sh 的 --admin-token 一致。
            强烈建议与节点 Token 分离，降低单密钥泄露风险
          </span>
        </el-form-item>
        <el-form-item v-if="!isEdit" label="Auth Token" prop="auth_token">
          <el-input
            v-model="form.auth_token"
            type="password"
            show-password
            placeholder="frpc 连接 frps 的认证 token，留空将自动生成"
            maxlength="256"
          />
          <span class="form-tip">
            frpc 连接 frps 的认证 Token（frps.toml 中 auth.token）。留空自动生成 32 位随机串，
            写入节点初始配置；frpc 客户端需使用相同 Token 才能连接。
            <b>编辑模式下不可修改，请在「节点配置」页维护</b>
          </span>
        </el-form-item>
        <el-form-item label="描述" prop="description">
          <el-input
            v-model="form.description"
            type="textarea"
            :rows="3"
            placeholder="节点描述"
            maxlength="1000"
            show-word-limit
          />
          <span class="form-tip">节点说明（选填），展示在节点详情与前台目录中；最多 1000 字</span>
        </el-form-item>
        <el-form-item label="是否免费">
          <el-switch v-model="form.is_free" />
          <span class="form-tip">标记该节点是否免费供社区使用（选填，默认免费）</span>
        </el-form-item>
        <el-form-item label="带宽限制" prop="bandwidth_limit">
          <el-input v-model="form.bandwidth_limit" placeholder="如：100Mbps" maxlength="50" />
          <span class="form-tip">节点带宽上限描述（选填，纯展示字段），如 100Mbps / 1Gbps</span>
        </el-form-item>
        <el-form-item label="Dashboard URL" prop="dashboard_url">
          <el-input v-model="form.dashboard_url" placeholder="面板访问地址" maxlength="500" />
          <span class="form-tip">
            节点 Dashboard 对外访问地址（选填，须以 http:// 或 https:// 开头）。
            前台节点详情展示「访问 Dashboard」链接
          </span>
        </el-form-item>
        <el-form-item label="Dashboard Token" prop="dashboard_token">
          <el-input
            v-model="form.dashboard_token"
            placeholder="免密访问 token（留空则需用户名密码）"
            maxlength="256"
          >
            <template #append>
              <el-button :icon="Refresh" @click="handleGenDashboardToken">
                随机生成
              </el-button>
            </template>
          </el-input>
          <span class="form-tip">
            Dashboard 免密访问 Token（选填，明文存储）。公开范围允许免密登录时，访客可直接进入面板。
            可点击「随机生成」或启用下方自动刷新
          </span>
        </el-form-item>
        <el-form-item label="Token 自动刷新" prop="token_refresh_hours">
          <el-input-number
            v-model="form.token_refresh_hours"
            :min="0"
            :max="720"
            :step="1"
            controls-position="right"
          />
          <span class="form-tip">
            小时，0=禁用，N=每 N 小时自动刷新 Dashboard Token（32 位随机串，经心跳热下发）。
            需在服务器端 crontab 配置 xfrp:token-refresh 才生效
          </span>
        </el-form-item>
        <el-form-item v-if="isEdit && lastRefreshedAt" label="上次刷新时间">
          <span class="form-tip">{{ lastRefreshedAt }}</span>
        </el-form-item>
        <el-form-item label="是否公开显示">
          <el-switch v-model="form.is_public" />
          <span class="form-tip">
            开启后将在前台公开页顶部「自营节点」精选区块展示；
            关闭则仅后台可见（不影响 frpc 连接）
          </span>
        </el-form-item>
        <PublicationFields v-model="form.public_fields"
          :visible="Boolean(form.is_public)" :name="form.name" :region="form.region"
          :description="form.description" :address="form.server_addr" :port="form.server_port"
          :dashboard="form.dashboard_url" :has-login="Boolean(form.dashboard_token || existingLogin)"
          :has-token="!isEdit || existingToken" />
        <el-form-item>
          <el-button type="primary" :loading="submitting" @click="handleSubmit">
            保存
          </el-button>
          <el-button @click="handleCancel">取消</el-button>
        </el-form-item>
      </el-form>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.page-title {
  font-size: 18px;
  font-weight: 600;
  margin-left: 8px;
}

.form-tip {
  margin-left: 12px;
  font-size: 12px;
  color: #909399;
}
</style>
