# XFrp Web 部署辅助文件

| 文件 | 用途 |
|------|------|
| `xfrp-queue-work.service` | systemd 守护 Queue Worker（推荐 Linux 生产环境） |
| `xfrp-queue-work.conf` | supervisor 守护 Queue Worker（无法使用 systemd 时） |
| `crontab.example` | 全量定时任务清单示例 |

## 为什么需要守护

`xfrp:queue-work` 必须常驻运行，负责消费异步任务（健康巡检 / AI 审核 /
Token 刷新 / 通知派发）。裸跑 `nohup` 无法在崩溃后自动拉起，生产环境应使用
systemd 或 supervisor：

```bash
# systemd
sudo cp xfrp-queue-work.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now xfrp-queue-work
journalctl -u xfrp-queue-work -f

# supervisor
sudo cp xfrp-queue-work.conf /etc/supervisor/conf.d/
sudo supervisorctl reread && sudo supervisorctl update
```

## 定时任务

```bash
crontab -e
# 粘贴 crontab.example 内容并修改路径
```

## Windows 部署

Windows 无 systemd / supervisor，使用 NSSM 注册 Windows 服务：

```powershell
nssm install XfrpQueueWork "C:\php\php.exe" "think xfrp:queue-work --memory=256"
nssm set XfrpQueueWork AppDirectory "D:\www\xfrp\web"
nssm start XfrpQueueWork
```
