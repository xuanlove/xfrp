<script setup lang="ts">
// 安装页 - xfrps 一键安装脚本与手动下载
import { computed, ref } from 'vue'
import { Document, Download, Monitor, Cpu, CopyDocument, InfoFilled } from '@element-plus/icons-vue'
import { useSiteSettings } from '../siteSettings'

// xfrps 发布版本号（与 frp 源码 pkg/util/version/version.go 保持一致）
const FRP_VERSION = '0.70.1'

// 支持的架构（对应发布包文件名后缀）
const ARCH_LIST: { suffix: string; label: string; desc: string }[] = [
  { suffix: 'amd64', label: 'amd64', desc: 'x86_64 / Intel / AMD 64 位' },
  { suffix: 'arm64', label: 'arm64', desc: 'ARM 64 位（树莓派 4/5、多数 ARM 服务器）' },
  { suffix: 'arm_hf', label: 'arm_hf', desc: 'ARMv7 硬浮点（树莓派 2/3 等）' },
  { suffix: 'arm', label: 'arm', desc: 'ARMv5/v6（树莓派 1/Zero 等）' },
  { suffix: 'mips64', label: 'mips64', desc: 'MIPS 64 位（大端）' },
  { suffix: 'mips64le', label: 'mips64le', desc: 'MIPS 64 位（小端）' },
  { suffix: 'mips', label: 'mips', desc: 'MIPS 32 位（大端）' },
  { suffix: 'mipsle', label: 'mipsle', desc: 'MIPS 32 位（小端）' },
  { suffix: 'riscv64', label: 'riscv64', desc: 'RISC-V 64 位' },
  { suffix: 'loong64', label: 'loong64', desc: '龙芯 LoongArch 64 位' },
]

const site = useSiteSettings()
const siteUrl = computed(() => site.value?.site_url || '')
const downloadBase = computed(() => {
  const base = site.value?.download_base_url || ''
  return base ? base.replace(/\/+$/, '') : ''
})

// 一键安装命令
const installCommand = computed(() => {
  const scriptUrl = siteUrl.value ? `${siteUrl.value.replace(/\/+$/, '')}/install.sh` : '/install.sh'
  if (downloadBase.value) {
    return `curl -fsSL ${scriptUrl} | bash -s -- --download-base ${downloadBase.value}`
  }
  return `curl -fsSL ${scriptUrl} | bash`
})

// 各架构下载地址
function downloadUrl(suffix: string): string {
  if (!downloadBase.value) return ''
  return `${downloadBase.value}/frp_${FRP_VERSION}_linux_${suffix}.tar.gz`
}

async function copyText(text: string) {
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success('已复制到剪贴板')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}
</script>

<template>
  <div class="install-view">
    <!-- 顶部说明 -->
    <div class="install-hero">
      <h1 class="install-hero__title">
        <el-icon><Monitor /></el-icon>
        xfrps 一键安装
      </h1>
      <p class="install-hero__desc">
        在任意 Linux 服务器上部署 XFrp 服务端（xfrps）。脚本会自动识别系统架构与发行版，
        交互式引导配置监听端口、认证 token、Dashboard 与心跳上报，并安装为 systemd 服务。
      </p>
    </div>

    <!-- 一键安装 -->
    <el-card shadow="never" class="install-card">
      <template #header>
        <div class="card-header">
          <span><el-icon><Download /></el-icon> 一键安装</span>
        </div>
      </template>

      <p class="install-tip">
        在服务器上以 <code>root</code> 用户执行以下命令，脚本会进入交互式安装流程：
      </p>

      <div class="command-box">
        <pre class="command-box__code">{{ installCommand }}</pre>
        <el-button
          class="command-box__copy"
          type="primary"
          plain
          :icon="CopyDocument"
          @click="copyText(installCommand)"
        >复制</el-button>
      </div>

      <el-alert
        v-if="!downloadBase"
        type="warning"
        :closable="false"
        show-icon
        title="尚未配置发布包下载地址"
        class="install-alert"
      >
        <p>管理员需先在「系统设置 → 下载基础地址」中配置发布包下载 URL（如 <code>https://domain/release</code>），
        并将打包好的 <code>frp_*.tar.gz</code> 上传到该地址。配置后，此处会展示一键安装命令与各架构下载链接。</p>
      </el-alert>

      <el-alert
        v-else
        type="info"
        :closable="false"
        show-icon
        title="安装参数说明"
        class="install-alert"
      >
        <p>脚本也支持通过命令行参数跳过交互，例如：</p>
        <pre class="install-alert__code">curl -fsSL {{ siteUrl || '/install.sh' }}/install.sh | bash -s -- \\
  --download-base {{ downloadBase }} \\
  --bind-port 7000 --token your-token --dashboard --report \\
  --report-url https://xfrp.example.com --report-name node-1 --report-token node-secret</pre>
      </el-alert>
    </el-card>

    <!-- 手动下载 -->
    <el-card shadow="never" class="install-card">
      <template #header>
        <div class="card-header">
          <span><el-icon><Cpu /></el-icon> 手动下载（{{ ARCH_LIST.length }} 种架构）</span>
        </div>
      </template>

      <p v-if="!downloadBase" class="install-tip">
        配置下载地址后，此处会展示各架构的发布包下载链接。
      </p>

      <div v-else class="arch-list">
        <div v-for="arch in ARCH_LIST" :key="arch.suffix" class="arch-item">
          <div class="arch-item__info">
            <span class="arch-item__name">{{ arch.label }}</span>
            <span class="arch-item__desc">{{ arch.desc }}</span>
          </div>
          <div class="arch-item__actions">
            <el-button
              link
              type="primary"
              :icon="Download"
              @click="copyText(downloadUrl(arch.suffix))"
            >复制链接</el-button>
          </div>
        </div>
      </div>
    </el-card>

    <!-- 说明 -->
    <el-card shadow="never" class="install-card">
      <template #header>
        <div class="card-header">
          <span><el-icon><InfoFilled /></el-icon> 脚本说明</span>
        </div>
      </template>

      <ul class="desc-list">
        <li><strong>自动识别架构</strong>：通过 <code>uname -m</code> 自动匹配 amd64 / arm64 / arm_hf / arm / mips64 / mips64le / mips / mipsle / riscv64 / loong64。</li>
        <li><strong>自动识别系统</strong>：读取 <code>/etc/os-release</code>，优先安装为 systemd 服务；无 systemd 时仅解压并生成配置。</li>
        <li><strong>交互式配置</strong>：引导填写监听端口、认证 token、Dashboard、心跳上报（<code>xfrpReport</code>）等。</li>
        <li><strong>安全提示</strong>：脚本不会以明文保存任何密码到日志，token 与 Dashboard 密码支持自动随机生成。</li>
        <li><strong>非交互模式</strong>：可通过 <code>-y/--yes</code> 或命令行参数跳过交互，适合自动化部署。</li>
      </ul>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.install-hero {
  background: #fff;
  border: 1px solid #e4e7ed;
  border-radius: 8px;
  padding: 24px;
  margin-bottom: 20px;

  &__title {
    margin: 0;
    font-size: 24px;
    font-weight: 700;
    color: #303133;
    display: flex;
    align-items: center;
    gap: 8px;
  }

  &__desc {
    margin: 8px 0 0;
    font-size: 14px;
    color: #606266;
    line-height: 1.7;
  }
}

.install-card {
  margin-bottom: 20px;
}

.card-header {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 600;

  .el-icon {
    color: #409eff;
  }
}

.install-tip {
  margin: 0 0 12px;
  font-size: 13px;
  color: #606266;
  line-height: 1.7;

  code {
    background: #f0f2f5;
    padding: 1px 6px;
    border-radius: 4px;
    color: #476582;
    font-family: 'SFMono-Regular', Consolas, monospace;
  }
}

.command-box {
  display: flex;
  align-items: stretch;
  gap: 8px;

  &__code {
    flex: 1;
    margin: 0;
    background: #1e1e1e;
    color: #d4d4d4;
    padding: 14px 16px;
    border-radius: 6px;
    font-family: 'SFMono-Regular', Consolas, monospace;
    font-size: 13px;
    line-height: 1.6;
    overflow-x: auto;
    white-space: pre-wrap;
    word-break: break-all;
  }

  &__copy {
    flex-shrink: 0;
  }
}

.install-alert {
  margin-top: 16px;

  p {
    margin: 0;
    line-height: 1.7;

    code {
      background: rgba(0, 0, 0, 0.05);
      padding: 0 4px;
      border-radius: 3px;
    }
  }

  &__code {
    margin: 8px 0 0;
    padding: 10px 12px;
    background: #f5f7fa;
    border-radius: 4px;
    font-size: 12px;
    font-family: 'SFMono-Regular', Consolas, monospace;
    line-height: 1.6;
    overflow-x: auto;
  }
}

.arch-list {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 12px;
}

.arch-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  border: 1px solid #e4e7ed;
  border-radius: 6px;
  padding: 12px 16px;
  transition: border-color 0.2s;

  &:hover {
    border-color: #409eff;
  }

  &__info {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  &__name {
    font-size: 15px;
    font-weight: 600;
    color: #303133;
    font-family: 'SFMono-Regular', Consolas, monospace;
  }

  &__desc {
    font-size: 12px;
    color: #909399;
  }
}

.desc-list {
  margin: 0;
  padding-left: 20px;
  line-height: 2;
  color: #606266;
  font-size: 13px;

  li {
    margin-bottom: 4px;
  }

  strong {
    color: #303133;
  }

  code {
    background: #f0f2f5;
    padding: 1px 6px;
    border-radius: 4px;
    color: #476582;
    font-family: 'SFMono-Regular', Consolas, monospace;
  }
}

@media (max-width: 768px) {
  .arch-list {
    grid-template-columns: 1fr;
  }

  .command-box {
    flex-direction: column;

    &__copy {
      width: 100%;
    }
  }
}
</style>
