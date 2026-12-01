"use client";

import Link from "next/link";
import { useState } from "react";
import { ArrowRight } from "lucide-react";
import { apiRequest } from "@/services/api/client";
import { useApiAction } from "@/components/api-ui";
import styles from "./public-auth.module.css";

type ForgotResult = {
  delivery: string;
  expires_in_seconds: number;
  development_code?: string;
};

export function ForgotPasswordPage() {
  const action = useApiAction();
  const [step, setStep] = useState<"request" | "reset" | "done">("request");
  const [email, setEmail] = useState("");
  const [sandboxCode, setSandboxCode] = useState<string | null>(null);
  const [code, setCode] = useState("");
  const [newPassword, setNewPassword] = useState("");

  return (
    <section className={styles.page} aria-labelledby="forgot-title">
      <div className={styles.layout}>
        <aside className={styles.visual} aria-label="Khôi phục tài khoản StudioHub">
          <div className={styles.visualContent}>
            <span className={styles.visualTag}><span aria-hidden="true" />StudioHub · Khôi phục tài khoản</span>
            <div>
              <p className={styles.visualEyebrow}>An toàn &amp; nhanh chóng</p>
              <h2>Đặt lại mật khẩu<br />để tiếp tục <em>sáng tạo.</em></h2>
              <p className={styles.visualCopy}>Xác nhận mã khôi phục hợp lệ và thiết lập mật khẩu mới cho tài khoản của bạn.</p>
            </div>
            <div className={styles.visualFooter}>
              <span className={styles.visualMark} aria-hidden="true">S</span>
              <span><strong>Chế độ Sandbox</strong><small>Tạo mã xác nhận trực tiếp, không cần Email SMTP</small></span>
            </div>
          </div>
        </aside>
        <div className={styles.panel}>
          <p className={styles.eyebrow}>StudioHub / Tài khoản</p>
          <h1 id="forgot-title">{step === "done" ? "Đã đặt lại mật khẩu" : "Khôi phục mật khẩu"}</h1>
          <p className={styles.intro}>
            {step === "request"
              ? "Nhập email tài khoản để nhận mã khôi phục gồm 6 chữ số (hiệu lực 15 phút)."
              : step === "reset"
                ? `Nhập mã xác nhận đã tạo cho ${email} và mật khẩu mới (tối thiểu 8 ký tự).`
                : "Mật khẩu của bạn đã được cập nhật thành công."}
          </p>

          {step === "request" && (
            <form
              aria-busy={action.busy}
              onSubmit={event => {
                event.preventDefault();
                if (action.busy) return;
                void action.run(async () => {
                  const res = await apiRequest<ForgotResult>("/api/auth/forgot-password", {
                    method: "POST",
                    body: { email },
                  });
                  setSandboxCode(res.development_code ?? null);
                  if (res.development_code) setCode(res.development_code);
                  setStep("reset");
                });
              }}
            >
              <fieldset disabled={action.busy} className={styles.fields}>
                <label htmlFor="reset-email">
                  Email tài khoản
                  <input
                    id="reset-email"
                    name="email"
                    type="email"
                    required
                    maxLength={150}
                    value={email}
                    onChange={e => setEmail(e.target.value)}
                    placeholder="customer@studio.local"
                  />
                </label>
                {action.error && <p role="alert" className={styles.errorBox}>{action.error}</p>}
                <button className={styles.submit} type="submit">
                  {action.busy ? "Đang tạo mã…" : "Tạo mã khôi phục"}
                  <ArrowRight size={18} aria-hidden="true" />
                </button>
              </fieldset>
            </form>
          )}

          {step === "reset" && (
            <form
              aria-busy={action.busy}
              onSubmit={event => {
                event.preventDefault();
                if (action.busy) return;
                void action.run(async () => {
                  await apiRequest("/api/auth/reset-password", {
                    method: "POST",
                    body: { email, code, new_password: newPassword },
                  });
                  setStep("done");
                });
              }}
            >
              <fieldset disabled={action.busy} className={styles.fields}>
                {sandboxCode && (
                  <p role="status" className={styles.hint}>
                    Mã xác nhận sandbox (môi trường thử nghiệm): <strong>{sandboxCode}</strong>
                  </p>
                )}
                <label htmlFor="reset-code">
                  Mã khôi phục (6 chữ số)
                  <input
                    id="reset-code"
                    name="code"
                    required
                    minLength={6}
                    maxLength={12}
                    value={code}
                    onChange={e => setCode(e.target.value)}
                    placeholder="Nhập mã 6 chữ số"
                  />
                </label>
                <label htmlFor="reset-password">
                  Mật khẩu mới
                  <input
                    id="reset-password"
                    name="new_password"
                    type="password"
                    required
                    minLength={8}
                    maxLength={72}
                    value={newPassword}
                    onChange={e => setNewPassword(e.target.value)}
                    placeholder="Ít nhất 8 ký tự"
                  />
                </label>
                {action.error && <p role="alert" className={styles.errorBox}>{action.error}</p>}
                <button className={styles.submit} type="submit">
                  {action.busy ? "Đang cập nhật…" : "Xác nhận đổi mật khẩu"}
                  <ArrowRight size={18} aria-hidden="true" />
                </button>
              </fieldset>
            </form>
          )}

          {step === "done" && (
            <div className={styles.fields}>
              <Link className={styles.submit} href="/login">
                Đăng nhập bằng mật khẩu mới
                <ArrowRight size={18} aria-hidden="true" />
              </Link>
            </div>
          )}

          <p className={styles.switch}>
            Nhớ mật khẩu rồi? <Link href="/login">Quay lại đăng nhập</Link>
          </p>
        </div>
      </div>
    </section>
  );
}
