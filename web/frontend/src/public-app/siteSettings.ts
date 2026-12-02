// 公开站点共享的网站设置（标题、描述、备案号、版权等）
// 使用模块级单例，App 与各页面共享同一份数据，仅请求一次
import { ref } from 'vue'
import { fetchPublicSettings, type PublicSettings } from './api'

const site = ref<PublicSettings | null>(null)
let loaded = false

export function useSiteSettings() {
  if (!loaded) {
    loaded = true
    fetchPublicSettings()
      .then((s) => {
        site.value = s
      })
      .catch(() => {
        // 忽略：获取失败时回退到各处的默认文案
      })
  }
  return site
}
