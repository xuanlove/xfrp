<script setup lang="ts">
// 公共节点编辑/创建
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, Refresh, CopyDocument } from '@element-plus/icons-vue'
import {
  createPublicNode,
  getPublicNode,
  refreshPublicNodeToken,
  updatePublicNode,
  type PublicNodePayload,
} from '@/api/publicNode'
import { countryOptions, getProvincesByCountry } from '@/data/regions'
import PublicationFields from '@/components/PublicationFields.vue'
import { useAuthStore } from '@/stores/auth'

const route = useRoute()
const router = useRouter()
const existingToken = ref(false)
const existingLogin = ref(false)
const approved = ref(true)
const auth = useAuthStore()

const isEdit = computed(() => !!route.params.id)
const nodeId = computed(() => Number(route.params.id) || 0)
const submitting = ref(false)
const loading = ref(false)
const refreshingToken = ref(false)
const lastRefreshedAt = ref('')
const installCommand = ref('')

const form = reactive<PublicNodePayload>({
  name: '',
  tag: 'public',
  region: '',
  country: '',
  server_addr: '',
  server_port: 7000,
  dashboard_url: '',
  public_fields: 0,
  is_visible: true,
  description: '',
  is_free: true,
  bandwidth_limit: '',
  token: '',
  frp_type: 'frp',
  api_base_url: '',
  api_user: '',
  api_password: '',
  node_token: '',
  admin_secret: '',
  dashboard_token: '',
  token_refresh_hours: 0,
})

const formRef = ref()

// URL 格式校验（api_base_url / dashboard_url）
const urlValidator = (_rule: any, value: string, callback: (err?: Error) => void) => {
  if (!value || value === '') return callback()
  if (!/^https?:\/\/.+/i.test(value)) {
    return callback(new Error('请输入合法的 URL，以 http:// 或 https:// 开头'))
  }
  return callback()
}

// 校验规则：XFrp 节点的 API 连接信息为必填（与自营节点一致）
const rules = computed(() => ({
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
  ...(form.frp_type === 'xfrp'
    ? {
        api_base_url: [
          { required: true, message: '请输入 API 基础 URL', trigger: 'blur' },
          { validator: urlValidator, trigger: 'blur' },
        ],
        api_user: [
          { required: true, message: '请输入 API 用户名', trigger: 'blur' },
          { max: 100, message: '长度不能超过 100 个字符', trigger: 'blur' },
        ],
      }
    : {}),
  dashboard_url: [{ validator: urlValidator, trigger: 'blur' }],
  description: [{ max: 1000, message: '长度不能超过 1000 个字符', trigger: 'blur' }],
  region: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  country: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  bandwidth_limit: [{ max: 50, message: '长度不能超过 50 个字符', trigger: 'blur' }],
  token: [{ max: 256, message: '长度不能超过 256 个字符', trigger: 'blur' }],
}))

const tagOptions = [
  { label: '官方', value: 'official' as const },
  { label: '公共', value: 'public' as const },
]

const frpTypeOptions = [
  { label: '官方 frp', value: 'frp' as const },
  { label: 'XFrp', value: 'xfrp' as const },
]

// 地区（省）选项：根据所选国家联动
const regionOptions = computed(() =>
  getProvincesByCountry(form.country).map((name) => ({ label: name, value: name }))
)

// 切换国家时清空地区
function handleCountryChange() {
  form.region = ''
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

async function loadNode() {
  if (!isEdit.value) return
  loading.value = true
  try {
    const node = await getPublicNode(nodeId.value)
    form.name = node.name
    form.tag = node.tag
    form.region = node.region
    form.country = node.country
    form.server_addr = node.server_addr
    form.server_port = node.server_port
    form.dashboard_url = node.dashboard_url
    form.public_fields = node.public_fields || 0
    existingLogin.value = Boolean(node.dashboard_token || node.has_dashboard_token)
    existingToken.value = node.has_token
    form.is_visible = Boolean(node.is_visible)
    approved.value = node.audit_status === 'approved'
    form.description = node.description
    form.is_free = node.is_free
    form.bandwidth_limit = node.bandwidth_limit
    form.token = ''
    form.frp_type = node.frp_type || 'frp'
    form.api_base_url = node.api_base_url || ''
    form.api_user = node.api_user || ''
    form.api_password = ''
    form.node_token = ''
    // admin_secret 留空表示不修改
    form.admin_secret = ''
    // dashboard_token 明文仅管理员/提交者回显；无权限时留空（后端空串=不修改）
    form.dashboard_token = node.dashboard_token || ''
    form.token_refresh_hours = node.token_refresh_hours ?? 0
    lastRefreshedAt.value = node.token_refreshed_at ?? ''
    installCommand.value = node.install_command || ''
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点失败')
  } finally {
    loading.value = false
  }
}

async function handleSubmit() {
  if (!formRef.value) return
  try {
    await formRef.value.validate()
  } catch {
    return
  }
  submitting.value = true
  try {
    const payload: PublicNodePayload = { ...form }
    if (isEdit.value) {
      if (!payload.token) delete payload.token
      if (!payload.api_password) delete payload.api_password
      if (!payload.node_token) delete payload.node_token
      if (!payload.admin_secret) delete payload.admin_secret
      // 无明文回显权限时留空表示不修改，避免误清空已发布 Token
      if (!payload.dashboard_token) delete payload.dashboard_token
      await updatePublicNode(nodeId.value, payload)
      ElMessage.success('更新成功')
    } else {
      await createPublicNode(payload)
      ElMessage.success('创建成功')
    }
    router.push('/public-nodes')
  } catch (e: any) {
    ElMessage.error(e.message || '保存失败')
  } finally {
    submitting.value = false
  }
}

// 手动刷新 Dashboard Token（仅 XFrp 节点，公开范围由访客权限决定）
async function handleRefreshToken() {
  try {
    await ElMessageBox.confirm(
      `确定要立即刷新节点 "${form.name}" 的 Dashboard Token 吗？新 Token 将立即生成，公开范围由访客权限决定。`,
      '刷新 Dashboard Token',
      { type: 'warning' },
    )
  } catch {
    return
  }
  refreshingToken.value = true
  try {
    const result = await refreshPublicNodeToken(nodeId.value)
    ElMessage.success(
      `Token 刷新成功（${result.old_token_len} → ${result.new_token_len} 位），公开范围由访客权限决定`,
    )
    await loadNode()
  } catch (e: any) {
    ElMessage.error(e.message || '刷新 Token 失败')
  } finally {
    refreshingToken.value = false
  }
}

// 复制一键安装命令
async function copyInstall() {
  const cmd = installCommand.value
  if (!cmd) return
  try {
    await navigator.clipboard.writeText(cmd)
    ElMessage.success('已复制安装命令')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

function handleCancel() {
  router.back()
}

onMounted(loadNode)
</script>

<template>
  <div class="app-container" v-loading="loading">
    <div class="mb-16">
      <el-button :icon="ArrowLeft" @click="handleCancel">返回</el-button>
      <span class="page-title">{{ isEdit ? '编辑公共节点' : '新建公共节点' }}</span>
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
          <span class="form-tip">节点唯一标识，展示在公共目录与详情页；长度 2-100</span>
        </el-form-item>
        <el-form-item label="标签" prop="tag">
          <el-select
            v-model="form.tag"
            style="width: 100%"
            :disabled="isEdit && !auth.canManageAllPublicNodes"
          >
            <el-option v-for="o in tagOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
          <span class="form-tip">
            节点分类：官方 / 公共。仅 superadmin/admin 可修改；
            社区提交节点固定为「公共」，避免伪装官方节点
          </span>
        </el-form-item>
        <el-form-item label="FRP 版本" prop="frp_type">
          <el-radio-group v-model="form.frp_type">
            <el-radio-button v-for="o in frpTypeOptions" :key="o.value" :value="o.value">
              {{ o.label }}
            </el-radio-button>
          </el-radio-group>
          <span class="form-tip">
            节点运行的内网穿透版本：官方 frp（仅连接信息）或 XFrp（含远程配置管理/心跳上报）。
            切换类型后下方字段会相应变化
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
            节点服务器公网 IP 或域名（必填）。前台目录展示、frpc 客户端连接均使用此地址
          </span>
        </el-form-item>
        <el-form-item label="服务器端口" prop="server_port">
          <el-input-number v-model="form.server_port" :min="1" :max="65535" />
          <span class="form-tip">frps 监听端口（必填，1-65535，默认 7000）</span>
        </el-form-item>
        <el-form-item label="Dashboard URL" prop="dashboard_url">
          <el-input v-model="form.dashboard_url" placeholder="面板访问地址" maxlength="500" />
          <span class="form-tip">
            节点 Dashboard 对外访问地址（选填，须以 http:// 或 https:// 开头）。
            前台节点详情展示「访问 Dashboard」链接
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
        <el-form-item label="访问 Token" prop="token">
          <el-input
            v-model="form.token"
            type="password"
            show-password
            :placeholder="isEdit ? '留空表示不修改' : '可选，留空表示无需 token'"
            maxlength="256"
          />
          <span class="form-tip">
            frpc 连接认证 Token（frps.toml 中 auth.token，选填）。
            前台目录/详情展示用于客户端连接；AES-256-GCM 加密存储
          </span>
        </el-form-item>

        <!-- 官方 frp：Dashboard API 连接配置（选填，配置后检测时获取代理数/流量/vhost 端口） -->
        <template v-if="form.frp_type === 'frp'">
          <el-divider content-position="left">Dashboard API 连接配置</el-divider>
          <el-form-item label="API 基础 URL">
            <el-input
              v-model="form.api_base_url"
              placeholder="如：http://1.2.3.4:7500（frps Dashboard 地址，选填）"
              maxlength="500"
            />
            <span class="form-tip">
              frps Dashboard 地址（选填，须以 http:// 或 https:// 开头）。
              配置后巡检自动获取代理数/流量/vhost 端口并更新前台展示
            </span>
          </el-form-item>
          <el-form-item label="Dashboard 用户名">
            <el-input
              v-model="form.api_user"
              placeholder="Dashboard 登录用户名（选填）"
              maxlength="100"
            />
            <span class="form-tip">Dashboard 登录用户名（选填），用于巡检时访问 frps 管理 API</span>
          </el-form-item>
          <el-form-item label="Dashboard 密码">
            <el-input
              v-model="form.api_password"
              type="password"
              show-password
              :placeholder="isEdit ? '留空表示不修改' : 'Dashboard 登录密码（选填）'"
              maxlength="256"
            />
            <span class="form-tip">Dashboard 登录密码（选填，编辑留空不修改）；AES-256-GCM 加密存储</span>
          </el-form-item>
        </template>

        <!-- XFrp 专属字段 -->
        <template v-if="form.frp_type === 'xfrp'">
          <el-divider content-position="left">XFrp 专属配置</el-divider>
          <el-form-item label="API 基础 URL" prop="api_base_url">
            <el-input
              v-model="form.api_base_url"
              placeholder="如：http://1.2.3.4:7500"
              maxlength="500"
            />
            <span class="form-tip">
              frps Dashboard 地址（必填，须以 http:// 或 https:// 开头）。
              后台通过该地址调用 frps 管理 API 做健康检测、远程下发配置
            </span>
          </el-form-item>
          <el-form-item label="API 用户名" prop="api_user">
            <el-input v-model="form.api_user" placeholder="Dashboard 登录用户名" maxlength="100" />
            <span class="form-tip">
              Dashboard 登录用户名（必填）。用于后台以 BasicAuth 访问 frps 管理 API，
              需与 frps.toml 中 webServer.user 一致
            </span>
          </el-form-item>
          <el-form-item label="API 密码">
            <el-input
              v-model="form.api_password"
              type="password"
              show-password
              :placeholder="isEdit ? '留空表示不修改' : 'Dashboard 登录密码'"
              maxlength="256"
            />
            <span class="form-tip">
              Dashboard 登录密码（创建必填，编辑留空不修改）。
              AES-256-GCM 加密存储，后台用于 BasicAuth 访问 frps 管理 API
            </span>
          </el-form-item>
          <el-form-item label="节点令牌">
            <el-input
              v-model="form.node_token"
              type="password"
              show-password
              :placeholder="isEdit ? '留空表示不修改' : 'XFrp 节点令牌（Node Token，可选）'"
              maxlength="256"
            />
            <span class="form-tip">
              节点心跳上报鉴权 Token（X-Public-Node-Token）。创建留空自动生成，
              需与 install.sh 的 --report-token 一致；AES-256-GCM 加密存储
            </span>
          </el-form-item>
          <el-form-item label="Admin 密钥" v-if="auth.canManageAllPublicNodes">
            <el-input
              v-model="form.admin_secret"
              type="password"
              show-password
              :placeholder="isEdit ? '留空表示不修改' : 'Admin API 签名密钥（可选，独立于节点令牌）'"
              maxlength="256"
            />
            <span class="form-tip">
              Admin API 签名密钥，独立于节点令牌，用于后台远程管理 frps 时的 HMAC-SHA256 签名。
              留空自动生成；需与 install.sh 的 --admin-token 一致。社区提交不开放此字段（由系统生成）
            </span>
          </el-form-item>
          <el-form-item label="Dashboard Token" v-if="auth.canManageAllPublicNodes">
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
          <el-form-item label="Token 自动刷新" v-if="auth.canManageAllPublicNodes">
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
          <el-form-item v-if="isEdit" label="上次刷新时间">
            <span class="form-tip">{{ lastRefreshedAt || '未刷新过' }}</span>
            <el-button
              size="small"
              :icon="Refresh"
              :loading="refreshingToken"
              style="margin-left: 12px"
              @click="handleRefreshToken"
            >
              立即刷新
            </el-button>
            <span class="form-tip">手动生成新 32 位随机 Token，公开范围由访客权限决定</span>
          </el-form-item>
        </template>

        <el-form-item v-if="auth.canManageAllPublicNodes" label="公开目录">
          <el-switch v-model="form.is_visible" />
          <span class="form-tip">仅审核通过的节点会出现在目录中</span>
        </el-form-item>
        <PublicationFields v-if="auth.canManageAllPublicNodes" v-model="form.public_fields"
          :visible="Boolean(form.is_visible && approved)" :name="form.name" :region="form.region"
          :description="form.description" :address="form.server_addr" :port="form.server_port"
          :dashboard="form.dashboard_url" :has-login="Boolean(form.dashboard_token || existingLogin)"
          :has-token="Boolean(form.token || existingToken)" />
        <el-form-item>
          <el-button type="primary" :loading="submitting" @click="handleSubmit">
            保存
          </el-button>
          <el-button @click="handleCancel">取消</el-button>
        </el-form-item>
      </el-form>

      <!-- 一键安装脚本（仅 xfrp 类型节点） -->
      <el-card
        v-if="isEdit && form.frp_type === 'xfrp' && installCommand"
        shadow="never"
        class="install-card"
      >
        <template #header>
          <div class="install-header">
            <span>一键安装脚本</span>
            <el-button link type="primary" :icon="CopyDocument" @click="copyInstall">
              复制命令
            </el-button>
          </div>
        </template>
        <pre class="install-command">{{ installCommand }}</pre>
        <div class="install-tip">
          在节点服务器上以 root 用户执行上述命令，将自动下载并配置 xfrps、安装为 systemd 服务，并以公共节点身份向本平台注册心跳。
        </div>
      </el-card>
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

.install-card {
  margin-top: 20px;
  max-width: 720px;
}

.install-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-weight: 600;
}

.install-command {
  margin: 0;
  padding: 14px 16px;
  background: #1e1e1e;
  color: #d4d4d4;
  border-radius: 6px;
  font-family: 'SFMono-Regular', Consolas, monospace;
  font-size: 13px;
  line-height: 1.7;
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-all;
}

.install-tip {
  margin-top: 10px;
  font-size: 12px;
  color: #909399;
  line-height: 1.6;
}
</style>
