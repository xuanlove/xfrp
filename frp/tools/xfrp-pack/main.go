// xfrp-pack 按 frp 官方 package.sh 的结构生成发布包。
// 在 Windows 上系统 tar 无法设置可执行位，因此使用 archive/tar 显式指定：
//   - frps / frpc (及 frps.exe / frpc.exe) -> 0755
//   - *.toml / LICENSE                    -> 0644
//
// Windows 目标打包为 zip，其余为 tar.gz。
// 输入目录结构：bin/dist/${suffix}/frps(|.exe) 和 bin/dist/${suffix}/frpc(|.exe)
package main

import (
	"archive/tar"
	"archive/zip"
	"compress/gzip"
	"crypto/sha256"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
)

type target struct {
	os, arch, suffix string
}

func main() {
	version := flag.String("version", "0.70.1", "frp 版本号")
	inDir := flag.String("in", "bin/dist", "二进制所在目录（按 suffix 分子目录）")
	outDir := flag.String("out", "release/packages", "输出目录")
	confDir := flag.String("conf", "conf", "配置文件目录")
	licenseFile := flag.String("license", "LICENSE", "LICENSE 文件路径（不存在则跳过）")
	flag.Parse()

	// 与 build-all.ps1 的 17 个编译目标完全对齐
	targets := []target{
		{"linux", "amd64", "linux_amd64"},
		{"linux", "386", "linux_386"},
		{"linux", "arm64", "linux_arm64"},
		{"linux", "arm", "linux_arm_v5"},
		{"linux", "arm", "linux_arm_v6"},
		{"linux", "arm", "linux_arm_v7"},
		{"linux", "mips", "linux_mips"},
		{"linux", "mipsle", "linux_mipsle"},
		{"linux", "mips64", "linux_mips64"},
		{"linux", "mips64le", "linux_mips64le"},
		{"linux", "riscv64", "linux_riscv64"},
		{"linux", "s390x", "linux_s390x"},
		{"darwin", "amd64", "darwin_amd64"},
		{"darwin", "arm64", "darwin_arm64"},
		{"windows", "amd64", "windows_amd64"},
		{"windows", "386", "windows_386"},
		{"windows", "arm64", "windows_arm64"},
	}

	if err := os.MkdirAll(*outDir, 0o755); err != nil {
		fatal(err)
	}

	built, skipped := 0, 0
	for _, t := range targets {
		ext := ""
		if t.os == "windows" {
			ext = ".exe"
		}
		frps := filepath.Join(*inDir, t.suffix, "frps"+ext)
		frpc := filepath.Join(*inDir, t.suffix, "frpc"+ext)
		if !exists(frps) || !exists(frpc) {
			fmt.Printf("SKIP %s（缺少二进制）\n", t.suffix)
			skipped++
			continue
		}
		dirName := fmt.Sprintf("frp_%s_%s", *version, t.suffix)
		out := filepath.Join(*outDir, dirName)
		var err error
		if t.os == "windows" {
			out += ".zip"
			err = packZip(out, dirName, t, frps, frpc, *confDir, *licenseFile)
		} else {
			out += ".tar.gz"
			err = packTarGz(out, dirName, t, frps, frpc, *confDir, *licenseFile)
		}
		if err == nil {
			err = writeChecksum(out)
		}
		if err != nil {
			fmt.Printf("FAIL %s: %v\n", t.suffix, err)
			os.Exit(1)
		}
		fmt.Printf("OK   %s\n", dirName)
		built++
	}
	fmt.Printf("\n完成：%d 个包，跳过 %d\n", built, skipped)
}

func writeChecksum(path string) error {
	file, err := os.Open(path)
	if err != nil {
		return err
	}
	defer file.Close()

	digest := sha256.New()
	if _, err := io.Copy(digest, file); err != nil {
		return err
	}
	line := fmt.Sprintf("%x  %s\n", digest.Sum(nil), filepath.Base(path))
	return os.WriteFile(path+".sha256", []byte(line), 0o644)
}

// entry 描述包内一个普通文件：name 相对包根目录，src 源文件绝对/相对路径，mode 权限位
type entry struct {
	name, src string
	mode      int64
}

// buildEntries 构建包内文件清单，缺失的附加文件（toml/LICENSE）自动跳过。
// frps/frpc 一律 0755（含 Windows 的 .exe，以满足部署到混合环境时解压即用）。
func buildEntries(t target, frps, frpc, confDir, licenseFile string) []entry {
	binMode := int64(0o755)
	cfgMode := int64(0o644)
	frpsName, frpcName := "frps", "frpc"
	if t.os == "windows" {
		frpsName, frpcName = "frps.exe", "frpc.exe"
	}
	entries := []entry{
		{frpsName, frps, binMode},
		{frpcName, frpc, binMode},
	}
	frpsToml := filepath.Join(confDir, "frps.toml")
	frpcToml := filepath.Join(confDir, "frpc.toml")
	if exists(frpsToml) {
		entries = append(entries, entry{"frps.toml", frpsToml, cfgMode})
	}
	if exists(frpcToml) {
		entries = append(entries, entry{"frpc.toml", frpcToml, cfgMode})
	}
	if licenseFile != "" && exists(licenseFile) {
		entries = append(entries, entry{"LICENSE", licenseFile, cfgMode})
	}
	return entries
}

func packTarGz(out, dirName string, t target, frps, frpc, confDir, licenseFile string) error {
	f, err := os.Create(out)
	if err != nil {
		return err
	}
	defer f.Close()
	gz := gzip.NewWriter(f)
	defer gz.Close()
	tw := tar.NewWriter(gz)
	defer tw.Close()

	if err := tw.WriteHeader(&tar.Header{
		Name:     dirName + "/",
		Mode:     0o755,
		Typeflag: tar.TypeDir,
	}); err != nil {
		return err
	}
	for _, e := range buildEntries(t, frps, frpc, confDir, licenseFile) {
		info, err := os.Stat(e.src)
		if err != nil {
			return err
		}
		hdr := &tar.Header{
			Name:     dirName + "/" + e.name,
			Mode:     e.mode,
			Size:     info.Size(),
			Typeflag: tar.TypeReg,
		}
		if err := tw.WriteHeader(hdr); err != nil {
			return err
		}
		src, err := os.Open(e.src)
		if err != nil {
			return err
		}
		if _, err := io.Copy(tw, src); err != nil {
			src.Close()
			return err
		}
		src.Close()
	}
	return nil
}

func packZip(out, dirName string, t target, frps, frpc, confDir, licenseFile string) error {
	f, err := os.Create(out)
	if err != nil {
		return err
	}
	defer f.Close()
	zw := zip.NewWriter(f)
	defer zw.Close()
	for _, e := range buildEntries(t, frps, frpc, confDir, licenseFile) {
		src, err := os.Open(e.src)
		if err != nil {
			return err
		}
		info, err := src.Stat()
		if err != nil {
			src.Close()
			return err
		}
		hdr, err := zip.FileInfoHeader(info)
		if err != nil {
			src.Close()
			return err
		}
		hdr.Name = dirName + "/" + e.name
		hdr.Method = zip.Deflate
		// 显式设置 Unix 权限位：frps.exe/frpc.exe = 0755，其余 0644。
		// SetMode 会把 Unix mode 写入 ExternalAttrs 高 16 位，
		// 解压到 Linux/macOS 时即可保留可执行位。
		hdr.SetMode(os.FileMode(e.mode))
		w, err := zw.CreateHeader(hdr)
		if err != nil {
			src.Close()
			return err
		}
		if _, err := io.Copy(w, src); err != nil {
			src.Close()
			return err
		}
		src.Close()
	}
	return nil
}

func exists(p string) bool {
	_, err := os.Stat(p)
	return err == nil
}

func fatal(err error) {
	fmt.Fprintln(os.Stderr, "错误：", err)
	os.Exit(1)
}
